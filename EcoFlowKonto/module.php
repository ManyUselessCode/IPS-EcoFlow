<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EcoProto.php';
require_once __DIR__ . '/../libs/EcoMqtt.php';

/**
 * EcoFlow Konto: meldet sich wie die Handy-App bei EcoFlow an, hält die MQTT-Verbindung (TLS, über
 * einen Client Socket) und verteilt die Meldungen an PowerOcean, Ladestation und Steckdosen.
 * Anmeldedaten stehen nur in den Einstellungen, Token und MQTT-Zugang nur im Arbeitsspeicher.
 */
class EcoFlowKonto extends IPSModuleStrict
{
    private const SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    private const AN_SOCKET = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    private const AN_GERAETE = '{C418EC96-8975-4C1C-B8C4-D3702929B88C}';
    private const DARSTELLUNG_SCHALTER = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';

    private const API = 'https://api.ecoflow.com';
    private const KEEPALIVE = 60;      // s, MQTT
    private const TAKT = 10;           // s
    private const STILLE = 300;        // s ohne jede Meldung, dann neu verbinden
    private const SITZUNG_MAX = 43200; // s, danach meldet sich das Konto beim nächsten Verbinden neu an
    private const WARTEN = [10, 30, 60, 300, 900, 1800]; // s zwischen den Versuchen
    private const ABGELEHNT_MAX = 3;   // so oft falsche Zugangsdaten, dann Schluss bis zum nächsten Übernehmen

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('EMail', '');
        $this->RegisterPropertyString('Passwort', '');
        $this->RegisterPropertyBoolean('Schalten', false);
        $this->RegisterTimer('Takt', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Takt\', 0);');
        $this->RegisterVariableBoolean('Verbunden', 'Verbunden', [
            'PRESENTATION'   => self::DARSTELLUNG_SCHALTER,
            'ICON_TRUE'      => 'cloud-check',
            'ICON_FALSE'     => 'cloud-xmark',
            'USE_ICON_FALSE' => true,
            'USAGE_TYPE'     => 0
        ], 1);
        $this->RegisterVariableString('Meldung', 'Meldung', '', 2);
    }

    public function GetCompatibleParents(): string
    {
        return json_encode(['type' => 'require', 'moduleIDs' => [self::SOCKET]]);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->beobachteSocket();
        foreach (['Sitzung', 'Eingang', 'Ablehnungen', 'Versuche'] as $puffer) {
            $this->SetBuffer($puffer, '');
        }
        $this->zustand('getrennt');
        $this->SetBuffer('Naechster', '0');

        if (trim($this->ReadPropertyString('EMail')) === '' || $this->ReadPropertyString('Passwort') === '') {
            $this->SetTimerInterval('Takt', 0);
            $this->schliesse();
            $this->melde('Zugangsdaten fehlen', false);
            $this->SetStatus(104);
            return;
        }
        $this->SetStatus(102);
        $this->SetTimerInterval('Takt', 1000);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELMESSAGE && ($Data[0] ?? 0) === KR_READY) {
            $this->ApplyChanges();
        } elseif ($Message === FM_CONNECT || $Message === FM_DISCONNECT) {
            $this->beobachteSocket();
        } elseif ($Message === IM_CHANGESTATUS && $SenderID === $this->socket()) {
            if (($Data[0] ?? 0) === 102) {
                $this->begruesse();
            } elseif (in_array($this->GetBuffer('Zustand'), ['wartet', 'verbunden'], true)) {
                $this->verloren('Verbindung getrennt');
            }
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        match ($Ident) {
            'Takt'    => $this->takt(),
            'Geraete' => $this->leseGeraeteNeu(),
            default   => throw new Exception('Unbekannte Aktion ' . $Ident)
        };
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['actions'] as &$aktion) {
            if (($aktion['name'] ?? '') === 'Liste') {
                $aktion['values'] = $this->liste();
            }
        }
        unset($aktion);
        return json_encode($form);
    }

    /** Geräte des Kontos als JSON: SN, Name, Art, Online. */
    public function Geraete(): string
    {
        return json_encode($this->liste(), JSON_UNESCAPED_UNICODE);
    }

    /** Zur Fehlersuche: je Gerät und Meldungsart die letzte Meldung (hex), ohne Zugangsdaten. */
    public function Pakete(): string
    {
        return $this->GetBuffer('Pakete') ?: '{}';
    }

    // ---- Datenfluss ----

    public function ReceiveData(string $JSONString): string
    {
        $neu = hex2bin(json_decode($JSONString, true)['Buffer'] ?? '');
        $schloss = 'ECOKONTO_' . $this->InstanceID;
        if ($neu === false || !IPS_SemaphoreEnter($schloss, 5000)) {
            return '';
        }
        try {
            $puffer = hex2bin($this->GetBuffer('Eingang')) . $neu;
            $pakete = EcoMqtt::pakete($puffer);
            $this->SetBuffer('Eingang', $pakete === null ? '' : bin2hex($puffer));
        } finally {
            IPS_SemaphoreLeave($schloss);
        }
        if ($pakete === null) {
            $this->verloren('Unlesbare Daten von EcoFlow');
            return '';
        }
        foreach ($pakete as $paket) {
            $this->verarbeite($paket);
        }
        return '';
    }

    /** Befehle der Geräte. Antwort: "ok" oder der Grund, warum nichts gesendet wurde. */
    public function ForwardData(string $JSONString): string
    {
        $d = json_decode($JSONString, true);
        if (!$this->ReadPropertyBoolean('Schalten')) {
            return 'Schalten ist im EcoFlow Konto ausgeschaltet';
        }
        if ($this->GetBuffer('Zustand') !== 'verbunden') {
            return 'Keine Verbindung zu EcoFlow';
        }
        $sn = (string) ($d['SN'] ?? '');
        $daten = hex2bin((string) ($d['Payload'] ?? ''));
        if (!isset($this->bekannte()[$sn]) || $daten === false || $daten === '') {
            return 'Gerät ' . $sn . ' gehört nicht zum Konto';
        }
        $ok = $this->veroeffentliche($sn, 'set', $daten) && $this->veroeffentliche($sn, 'get', EcoProto::abfrage());
        return $ok ? 'ok' : 'Senden fehlgeschlagen';
    }

    private function verarbeite(array $paket): void
    {
        switch ($paket['typ']) {
            case EcoMqtt::CONNACK:
                $code = ord($paket['inhalt'][1] ?? "\xFF");
                if ($code !== 0) {
                    $this->SetBuffer('Sitzung', '');
                    $this->verloren('EcoFlow lehnt die Verbindung ab (Code ' . $code . ')');
                    return;
                }
                $this->zustand('verbunden');
                $this->SetBuffer('LetzteMeldung', (string) time());
                $this->SetBuffer('Zeiten', '');
                $this->abonniere();
                $this->melde('Verbunden', true);
                $this->frage(time());
                break;
            case EcoMqtt::PUBLISH:
                $n = EcoMqtt::nachricht($paket);
                if ($n === null) {
                    return;
                }
                if ($n['id'] > 0) {
                    $this->anSocket(EcoMqtt::puback($n['id']));
                }
                $this->verteile($n['thema'], $n['daten']);
                break;
            case EcoMqtt::SUBACK:
                if (str_contains(substr($paket['inhalt'], 2), "\x80")) {
                    $this->LogMessage('EcoFlow verweigert ein Thema, einzelne Werte können fehlen', KL_WARNING);
                }
                break;
        }
    }

    private function verteile(string $thema, string $daten): void
    {
        if (preg_match('~^/app/device/property/(\w+)$~', $thema, $t) === 1) {
            $weg = 'push';
        } elseif (preg_match('~^/app/\w+/(\w+)/thing/property/(get|set)_reply$~', $thema, $t) === 1) {
            $weg = $t[2];
        } else {
            return;
        }
        $sn = $t[1];
        foreach (EcoProto::meldungen($daten) as $m) {
            if ($m['code'] === '-1' || $m['code'] === '-2' || $m['func'] === 0) {
                continue;
            }
            $this->SetBuffer('LetzteMeldung', (string) time());
            $this->SetBuffer('Versuche', '');
            $this->merke($sn, $weg, $m);
            $this->SendDataToChildren(json_encode([
                'DataID' => self::AN_GERAETE,
                'SN'     => $sn,
                'Weg'    => $weg,
                'Src'    => $m['src'],
                'Func'   => $m['func'],
                'Cmd'    => $m['cmd'],
                'Pdata'  => bin2hex($m['pdata'])
            ]));
        }
    }

    /** Letzte Meldung je Art merken, dazu Ladestationen, die nur über den PowerOcean sichtbar sind. */
    private function merke(string $sn, string $weg, array $m): void
    {
        $pakete = json_decode($this->GetBuffer('Pakete'), true) ?: [];
        $art = $sn . ' ' . $weg . ' ' . $m['func'] . '/' . $m['cmd'];
        if (isset($pakete[$art]) || count($pakete) < 80) {
            $pakete[$art] = ['Zeit' => time(), 'Anzahl' => ($pakete[$art]['Anzahl'] ?? 0) + 1, 'Src' => $m['src'], 'Hex' => substr(bin2hex($m['pdata']), 0, 2400)];
            $this->SetBuffer('Pakete', json_encode($pakete));
        }
        if ($m['func'] === 209 && $m['cmd'] === 8) {
            $wallbox = EcoProto::werte($m['pdata'])[1] ?? '';
            if (is_string($wallbox) && preg_match('/^[A-Za-z0-9]{16}$/', $wallbox) === 1) {
                $ueber = json_decode($this->GetBuffer('Ueber'), true) ?: [];
                if (!isset($ueber[$wallbox])) {
                    $ueber[$wallbox] = $sn;
                    $this->SetBuffer('Ueber', json_encode($ueber));
                }
            }
        }
    }

    // ---- Verbindung ----

    private function takt(): void
    {
        $this->SetTimerInterval('Takt', self::TAKT * 1000);
        $jetzt = time();
        $zustand = $this->GetBuffer('Zustand');
        if ($zustand === 'verbunden') {
            if ($jetzt - (int) $this->GetBuffer('LetzteMeldung') > self::STILLE) {
                $this->verloren('Seit ' . intdiv(self::STILLE, 60) . ' Minuten keine Daten');
                return;
            }
            $this->frage($jetzt);
        } elseif ($zustand === 'getrennt') {
            if ($jetzt >= (int) $this->GetBuffer('Naechster')) {
                $this->verbinde();
            }
        } elseif ($jetzt - (int) $this->GetBuffer('Seit') > 45) { // öffnet, wartet
            $this->SetBuffer('Sitzung', '');
            $this->verloren('EcoFlow antwortet nicht');
        }
    }

    private function verbinde(): void
    {
        $socket = $this->socket();
        if ($socket === 0) {
            $this->verloren('Kein Client Socket verbunden');
            return;
        }
        $sitzung = json_decode($this->GetBuffer('Sitzung'), true) ?: [];
        if (time() - ($sitzung['Zeit'] ?? 0) > self::SITZUNG_MAX) {
            try {
                $sitzung = $this->anmelden();
            } catch (EcoFlowAbgelehnt $e) {
                $anzahl = (int) $this->GetBuffer('Ablehnungen') + 1;
                $this->SetBuffer('Ablehnungen', (string) $anzahl);
                $this->verloren($e->getMessage());
                if ($anzahl >= self::ABGELEHNT_MAX) {
                    $this->SetTimerInterval('Takt', 0);
                    $this->SetStatus(201);
                    $this->LogMessage('Anmeldung bei EcoFlow ' . $anzahl . '-mal abgelehnt, keine weiteren Versuche: ' . $e->getMessage(), KL_ERROR);
                }
                return;
            } catch (Exception $e) {
                $this->verloren($e->getMessage());
                return;
            }
            $this->SetBuffer('Ablehnungen', '');
            $this->SetBuffer('Sitzung', json_encode($sitzung));
        }
        $this->schliesse();
        $this->SetBuffer('Eingang', '');
        $this->zustand('oeffnet');
        foreach (['Host' => $sitzung['Host'], 'Port' => $sitzung['Port'], 'UseSSL' => true, 'VerifyPeer' => true, 'VerifyHost' => true, 'Open' => true] as $name => $wert) {
            IPS_SetProperty($socket, $name, $wert);
        }
        @IPS_ApplyChanges($socket);
        if (IPS_GetInstance($socket)['InstanceStatus'] === 102) {
            $this->begruesse();
        }
    }

    /** MQTT-Anmeldung, sobald der Socket offen ist. Kommt über zwei Wege, gesendet wird einmal. */
    private function begruesse(): void
    {
        $schloss = 'ECOKONTO_Z_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($schloss, 1000)) {
            return;
        }
        $dran = $this->GetBuffer('Zustand') === 'oeffnet';
        if ($dran) {
            $this->zustand('wartet');
        }
        IPS_SemaphoreLeave($schloss);
        $s = json_decode($this->GetBuffer('Sitzung'), true) ?: [];
        if (!$dran || $s === []) {
            return;
        }
        $h = strtoupper(bin2hex(random_bytes(16)));
        $uuid = implode('-', [substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20)]);
        $this->anSocket(EcoMqtt::connect('ANDROID_' . $uuid . '_' . $s['User'], $s['Konto'], $s['Schluessel'], self::KEEPALIVE));
    }

    private function verloren(string $grund): void
    {
        $versuch = (int) $this->GetBuffer('Versuche');
        $this->SetBuffer('Versuche', (string) ($versuch + 1));
        $this->zustand('getrennt');
        $this->SetBuffer('Naechster', (string) (time() + self::WARTEN[min($versuch, count(self::WARTEN) - 1)]));
        $this->schliesse();
        $this->melde($grund, false);
        if ($versuch === 3) {
            $this->LogMessage('EcoFlow ist seit mehreren Versuchen nicht erreichbar: ' . $grund, KL_WARNING);
        }
    }

    private function schliesse(): void
    {
        $socket = $this->socket();
        if ($socket > 0 && IPS_GetProperty($socket, 'Open')) {
            IPS_SetProperty($socket, 'Open', false);
            @IPS_ApplyChanges($socket);
        }
    }

    /** Abfragen im Takt: Datenstrom offen halten, Zustand aller Geräte holen, MQTT-Ping. */
    private function frage(int $jetzt): void
    {
        $zeiten = json_decode($this->GetBuffer('Zeiten'), true) ?: [];
        $faellig = function (string $was, int $abstand) use (&$zeiten, $jetzt): bool {
            if ($jetzt - ($zeiten[$was] ?? 0) < $abstand) {
                return false;
            }
            $zeiten[$was] = $jetzt;
            return true;
        };
        if ($faellig('ping', 30)) {
            $this->anSocket(EcoMqtt::ping());
        }
        foreach ($this->bekannte() as $sn => $g) {
            $sn = (string) $sn;
            if ($g['Art'] === 'PowerOcean' && $faellig('strom ' . $sn, 20)) {
                $this->veroeffentliche($sn, 'set', EcoProto::strom($sn));
            }
            if ($faellig('alles ' . $sn, $g['Art'] === 'Steckdose' ? 120 : 300)) {
                $this->veroeffentliche($sn, 'get', EcoProto::abfrage());
            }
        }
        $this->SetBuffer('Zeiten', json_encode($zeiten));
    }

    private function abonniere(): void
    {
        $user = (json_decode($this->GetBuffer('Sitzung'), true) ?: [])['User'] ?? '';
        $themen = [];
        foreach (array_keys($this->bekannte()) as $sn) {
            $themen[] = '/app/device/property/' . $sn;
            $themen[] = '/app/' . $user . '/' . $sn . '/thing/property/get_reply';
            $themen[] = '/app/' . $user . '/' . $sn . '/thing/property/set_reply';
        }
        if ($themen !== []) {
            $this->anSocket(EcoMqtt::subscribe(1, $themen));
        }
    }

    private function veroeffentliche(string $sn, string $art, string $daten): bool
    {
        $user = (json_decode($this->GetBuffer('Sitzung'), true) ?: [])['User'] ?? '';
        return $this->anSocket(EcoMqtt::publish('/app/' . $user . '/' . $sn . '/thing/property/' . $art, $daten));
    }

    private function anSocket(string $daten): bool
    {
        $socket = $this->socket();
        if ($socket === 0 || IPS_GetInstance($socket)['InstanceStatus'] !== 102) {
            return false;
        }
        @$this->SendDataToParent(json_encode(['DataID' => self::AN_SOCKET, 'Buffer' => bin2hex($daten)]));
        return true;
    }

    // ---- EcoFlow-Anmeldung ----

    private function anmelden(): array
    {
        $a = $this->hole('/auth/login', null, [
            'email'      => trim($this->ReadPropertyString('EMail')),
            'password'   => base64_encode($this->ReadPropertyString('Passwort')),
            'scene'      => 'IOT_APP',
            'userType'   => 'ECOFLOW',
            'appVersion' => '4.1.2.02',
            'os'         => 'android',
            'osVersion'  => '12'
        ]);
        $token = (string) ($a['data']['token'] ?? '');
        $user = (string) ($a['data']['user']['userId'] ?? '');
        if ((string) ($a['code'] ?? '') !== '0' || $token === '' || $user === '') {
            throw new EcoFlowAbgelehnt('Anmeldung abgelehnt: ' . $this->kurz($a));
        }
        $z = $this->hole('/iot-auth/app/certification?userId=' . rawurlencode($user), $token);
        $d = $z['data'] ?? [];
        if ((string) ($z['code'] ?? '') !== '0' || empty($d['certificateAccount']) || empty($d['certificatePassword']) || empty($d['url'])) {
            throw new Exception('Kein Zugang zum Datendienst: ' . $this->kurz($z));
        }
        if (preg_match('/(^|\.)ecoflow\.com$/', (string) $d['url']) !== 1) {
            throw new Exception('Unerwarteter Datendienst: ' . $d['url']);
        }
        $this->speichereGeraete($this->hole('/iot-service/user/device', $token));
        return [
            'Zeit'       => time(),
            'Token'      => $token,
            'User'       => $user,
            'Host'       => (string) $d['url'],
            'Port'       => (int) ($d['port'] ?? 8883),
            'Konto'      => (string) $d['certificateAccount'],
            'Schluessel' => (string) $d['certificatePassword']
        ];
    }

    protected function hole(string $pfad, ?string $token, ?array $daten = null): array
    {
        $kopf = ['Content-Type: application/json', 'lang: de-de'];
        if ($token !== null) {
            $kopf[] = 'Authorization: Bearer ' . $token;
        }
        $c = curl_init(self::API . $pfad);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => $kopf,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS
        ]);
        if ($daten !== null) {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($daten));
        }
        $text = curl_exec($c);
        $fehler = curl_error($c);
        $http = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        if (!is_string($text)) {
            throw new Exception('EcoFlow nicht erreichbar: ' . $fehler);
        }
        $antwort = json_decode($text, true);
        if (!is_array($antwort) || $http >= 500) {
            throw new Exception('EcoFlow antwortet mit HTTP ' . $http);
        }
        return $antwort;
    }

    private function kurz(array $antwort): string
    {
        return substr((string) ($antwort['message'] ?? 'ohne Begründung'), 0, 120) . ' (Code ' . ($antwort['code'] ?? '?') . ')';
    }

    private function speichereGeraete(array $antwort): void
    {
        if ((string) ($antwort['code'] ?? '') !== '0') {
            throw new Exception('Geräteliste fehlt: ' . $this->kurz($antwort));
        }
        $geraete = [];
        $sammle = function (mixed $eintrag, string $schluessel) use (&$sammle, &$geraete): void {
            if (!is_array($eintrag)) {
                return;
            }
            $sn = (string) ($eintrag['sn'] ?? $eintrag['deviceSn'] ?? '');
            if ($sn === '' && preg_match('/^[A-Z0-9]{16}$/', $schluessel) === 1 && !array_is_list($eintrag)) {
                $sn = $schluessel;
            }
            if ($sn === '') {
                foreach ($eintrag as $k => $unter) {
                    $sammle($unter, (string) $k);
                }
            } elseif (preg_match('/^\w{8,32}$/', $sn) === 1) {
                $geraete[$sn] = [
                    'Name'   => (string) ($eintrag['deviceName'] ?? $eintrag['name'] ?? $eintrag['productName'] ?? $sn),
                    'Modell' => (string) ($eintrag['productName'] ?? ''),
                    'Art'    => $this->art($sn),
                    'Online' => (bool) ($eintrag['online'] ?? false)
                ];
            }
        };
        $sammle($antwort['data']['bound'] ?? [], '');
        $sammle($antwort['data']['share'] ?? [], '');
        $this->SetBuffer('Geraete', json_encode($geraete));
    }

    private function art(string $sn): string
    {
        return match (true) {
            preg_match('/^(R37|J32|HJ3|HC3|HJ31)/', $sn) === 1 => 'PowerOcean',
            preg_match('/^(C37|C10|AC31)/', $sn) === 1              => 'Ladestation',
            str_starts_with($sn, 'HW52')                        => 'Steckdose',
            default                                             => 'unbekannt'
        };
    }

    private function bekannte(): array
    {
        return json_decode($this->GetBuffer('Geraete'), true) ?: [];
    }

    private function liste(): array
    {
        $liste = [];
        $bekannt = $this->bekannte();
        $ueber = json_decode($this->GetBuffer('Ueber'), true) ?: [];
        foreach ($bekannt as $sn => $g) {
            $liste[] = ['SN' => (string) $sn, 'Name' => $g['Name'], 'Modell' => $g['Modell'], 'Art' => $g['Art'], 'Online' => $g['Online'], 'Ueber' => $ueber[$sn] ?? ''];
        }
        foreach ($ueber as $sn => $anlage) {
            if (!isset($bekannt[$sn])) {
                $liste[] = ['SN' => (string) $sn, 'Name' => 'PowerPulse', 'Modell' => 'PowerPulse', 'Art' => 'Ladestation', 'Online' => true, 'Ueber' => $anlage];
            }
        }
        return $liste;
    }

    private function leseGeraeteNeu(): void
    {
        $s = json_decode($this->GetBuffer('Sitzung'), true) ?: [];
        if ($s === []) {
            echo 'Noch nicht bei EcoFlow angemeldet.';
            return;
        }
        $this->speichereGeraete($this->hole('/iot-service/user/device', $s['Token']));
        if ($this->GetBuffer('Zustand') === 'verbunden') {
            $this->abonniere();
        }
        $this->UpdateFormField('Liste', 'values', json_encode($this->liste()));
    }

    // ---- Kleinkram ----

    private function socket(): int
    {
        $id = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        return $id > 0 && IPS_InstanceExists($id) ? $id : 0;
    }

    private function beobachteSocket(): void
    {
        $socket = $this->socket();
        foreach ($this->GetMessageList() as $sender => $nachrichten) {
            if ($sender !== $socket && in_array(IM_CHANGESTATUS, $nachrichten, true)) {
                $this->UnregisterMessage($sender, IM_CHANGESTATUS);
            }
        }
        if ($socket > 0) {
            $this->RegisterMessage($socket, IM_CHANGESTATUS);
        }
    }

    private function zustand(string $neu): void
    {
        $this->SetBuffer('Zustand', $neu);
        $this->SetBuffer('Seit', (string) time());
    }

    private function melde(string $text, bool $verbunden): void
    {
        if ($this->GetValue('Meldung') !== $text) {
            $this->SetValue('Meldung', $text);
        }
        if ($this->GetValue('Verbunden') !== $verbunden) {
            $this->SetValue('Verbunden', $verbunden);
        }
    }
}

/** EcoFlow hat die Zugangsdaten nicht angenommen. */
class EcoFlowAbgelehnt extends Exception
{
}
