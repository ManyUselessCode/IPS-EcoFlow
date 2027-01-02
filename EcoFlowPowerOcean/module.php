<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EcoGeraet.php';

/**
 * EcoFlow PowerOcean Plus: PV, Netz, Hausverbrauch, Akkus und Betriebsart.
 * Vorzeichen: Netz + Bezug / − Einspeisung, Batterie + Laden / − Entladen.
 * Solar-, Netz- und Hausenergie liefert die Anlage nicht, das Modul zählt sie aus der Leistung auf.
 */
class EcoFlowPowerOcean extends IPSModuleStrict
{
    use EcoGeraet;

    private const PLATZHALTER = 4294967295;
    private const ARCHIV = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const STANDORT = '{45E97A63-F870-408A-B259-2933F7EABF74}';
    /** Wert in der Kachel => Variable */
    private const KACHEL = ['solar' => 'Solar', 'verbrauch' => 'Verbrauch', 'netz' => 'Netz', 'batterie' => 'Batterie', 'ladestand' => 'Ladestand',
        'solarHeute' => 'SolarEnergie', 'verbrauchHeute' => 'VerbrauchEnergie', 'nettoHeute' => 'Netzbezug'];
    private const MODI = [0 => 'Eigenverbrauch', 1 => 'Zeittarif', 2 => 'Backup', 3 => 'Test', 4 => 'Netzladen', 5 => 'DRM', 6 => 'Fernsteuerung',
        7 => 'Standby', 8 => 'Akku-Kalibrierung', 9 => 'Zeitplan', 10 => 'Regelenergie', 11 => 'Drittanbieter', 12 => 'KI-Zeitplan', 13 => 'Kraken'];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('SN', '');
        $this->RegisterAttributeString('Akkus', '[]');
        $this->erstelle();
        $this->SetVisualizationType(2); // eigene HTML-Kachel, auch in der großen Ansicht (ab Symcon 9.1)
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $sn = trim($this->ReadPropertyString('SN'));
        $this->SetReceiveDataFilter('.*"SN":"' . ($sn === '' ? '-' : preg_quote($sn)) . '".*');
        $this->uebernimm();
        $this->SetStatus($sn === '' ? 104 : 102);
    }

    private function alleFelder(): array
    {
        $netz = self::wert('W', 0, 'utility-pole');
        $felder = [
            'Solar'           => ['f', 'Solar', 1, self::wert('W', 0, 'solar-panel')],
            'Verbrauch'       => ['f', 'Hausverbrauch', 2, self::wert('W', 0, 'house')],
            'Netz'            => ['f', 'Netz (+ Bezug, − Einspeisung)', 3, $netz],
            'Batterie'        => ['f', 'Batterie (+ Laden, − Entladen)', 4, self::wert('W', 0, 'battery-bolt')],
            'Ladestand'       => ['i', 'Ladestand', 5, self::wert('%', 0, 'battery-three-quarters')],
            'Restenergie'     => ['f', 'Restenergie', 6, self::wert('kWh', 2)],
            'BatterieZustand' => ['i', 'Batterie Zustand', 7, self::auswahl([0 => 'Bereit', 1 => 'Lädt', 2 => 'Entlädt'])],

            'SolarEnergie'     => ['f', 'Solar Energie', 10, self::wert('kWh', 2)],
            'VerbrauchEnergie' => ['f', 'Hausverbrauch Energie', 11, self::wert('kWh', 2)],
            'Netzbezug'        => ['f', 'Netzbezug', 12, self::wert('kWh', 2)],
            'Einspeisung'      => ['f', 'Einspeisung', 13, self::wert('kWh', 2)],
            'Geladen'          => ['f', 'Batterie geladen', 14, self::wert('kWh', 2)],
            'Entladen'         => ['f', 'Batterie entladen', 15, self::wert('kWh', 2)],

            'Arbeitsmodus'    => ['i', 'Arbeitsmodus', 20, self::auswahl(self::MODI), true],
            'Reserve'         => ['i', 'Notstromreserve', 21, self::regler(0, 100, 1, '%', 'battery-quarter'), true],
            'SolarUeberschuss' => ['i', 'Solarüberschuss ab', 22, self::regler(0, 100, 1, '%', 'sun'), true],
            'Ladegrenze'      => ['i', 'Ladegrenze', 23, self::wert('%')],
            'Einspeisemodus'  => ['i', 'Einspeisemodus', 24, self::auswahl([0 => 'Aus', 1 => 'Unbegrenzt', 2 => 'Nulleinspeisung', 3 => 'Begrenzt'])],
            'Einspeisegrenze' => ['i', 'Einspeisegrenze', 25, self::wert('W')],
            'LED'             => ['i', 'LED-Helligkeit', 26, self::regler(10, 100, 1, '%', 'lightbulb'), true],

            'Betriebszustand' => ['i', 'Betriebszustand', 30, self::auswahl([0 => '-', 1 => 'Initialisierung', 2 => 'Leerlauf', 3 => 'Start (externer Akku)',
                4 => 'Start (interner Akku)', 5 => 'Start (PV)', 6 => 'Start (Netz)', 7 => 'Läuft', 8 => 'Gestoppt', 9 => 'Wartung'])],
            'Netzstatus'      => ['i', 'Netzstatus', 31, self::auswahl([0 => 'In Ordnung', 1 => 'Kein Netz'])],
            'AkkuAnzahl'      => ['i', 'Akkus online', 32, self::wert('')],
            'Temperatur'      => ['f', 'Temperatur maximal', 33, self::wert('°C', 1, 'thermometer')],
            'Frequenz'        => ['f', 'Netzfrequenz', 34, self::wert('Hz', 2)],
            'FehlerAC'        => ['i', 'Fehlercode Wechselrichter AC', 35, self::wert('')],
            'FehlerDC'        => ['i', 'Fehlercode Wechselrichter DC', 36, self::wert('')],
            'Fehlercodes'     => ['s', 'Fehlercodes', 37, '']
        ];
        for ($i = 1; $i <= 3; $i++) {
            $felder['PV' . $i] = ['f', 'PV ' . $i . ' Leistung', 40 + 3 * $i, self::wert('W', 0, 'solar-panel')];
            $felder['PV' . $i . 'Spannung'] = ['f', 'PV ' . $i . ' Spannung', 41 + 3 * $i, self::wert('V', 1)];
            $felder['PV' . $i . 'Strom'] = ['f', 'PV ' . $i . ' Strom', 42 + 3 * $i, self::wert('A', 2)];
            $felder['L' . $i . 'Spannung'] = ['f', 'L' . $i . ' Spannung', 60 + 3 * $i, self::wert('V', 1)];
            $felder['L' . $i . 'Strom'] = ['f', 'L' . $i . ' Strom', 61 + 3 * $i, self::wert('A', 2)];
            $felder['L' . $i . 'Leistung'] = ['f', 'L' . $i . ' Leistung', 62 + 3 * $i, self::wert('W')];
            $felder['Netz' . $i] = ['f', 'Netz L' . $i, 80 + $i, $netz];
        }
        foreach (array_keys(json_decode($this->ReadAttributeString('Akkus'), true) ?: []) as $nr) {
            $a = 'Akku ' . ($nr + 1) . ' ';
            $p = 100 + 20 * $nr;
            foreach ([
                'Leistung'   => ['f', 'Leistung (+ Laden, − Entladen)', 'W', 0],
                'Ladestand'  => ['f', 'Ladestand', '%', 1],
                'Gesundheit' => ['f', 'Gesundheit', '%', 1],
                'Rest'       => ['f', 'Restenergie', 'kWh', 2],
                'Spannung'   => ['f', 'Spannung', 'V', 1],
                'Strom'      => ['f', 'Strom', 'A', 2],
                'TempMax'    => ['f', 'Zelltemperatur max', '°C', 1],
                'TempMin'    => ['f', 'Zelltemperatur min', '°C', 1],
                'TempMOS'    => ['f', 'Elektronik Temperatur', '°C', 1],
                'ZelleMax'   => ['f', 'Zellspannung max', 'mV', 0],
                'ZelleMin'   => ['f', 'Zellspannung min', 'mV', 0],
                'Zyklen'     => ['i', 'Zyklen', '', 0],
                'Geladen'    => ['f', 'Geladen', 'kWh', 2],
                'Entladen'   => ['f', 'Entladen', 'kWh', 2],
                'Fehler'     => ['i', 'Fehlercode', '', 0]
            ] as $ident => [$typ, $name, $einheit, $stellen]) {
                $felder['Akku' . ($nr + 1) . $ident] = [$typ, $a . $name, $p++, self::wert($einheit, $stellen)];
            }
        }
        return $felder;
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        $sn = trim($this->ReadPropertyString('SN'));
        switch ($Ident) {
            case 'Pruefen':
                $this->pruefe(10);
                $this->kachelAktualisieren(); // Tageswechsel und Dämmerung, auch ohne neue Werte
                return;
            case 'Arbeitsmodus':
                if (!in_array((int) $Value, [0, 12], true)) {
                    throw new Exception('Umschalten geht nur auf Eigenverbrauch und KI-Zeitplan, die anderen Modi nur in der App');
                }
                $this->sende($sn, EcoProto::befehl(96, 98, EcoProto::zahl(1, (int) $Value), $sn, false));
                return;
            case 'Reserve':
            case 'SolarUeberschuss':
                // Beide Grenzen gehen immer zusammen, sonst verstellt die Anlage die andere.
                if (!$this->gibtEs('Reserve') || !$this->gibtEs('SolarUeberschuss')) {
                    throw new Exception('Die Anlage hat Reserve und Solarüberschuss noch nicht gemeldet');
                }
                $wert = $this->grenze($Value, 0, 100);
                $reserve = $Ident === 'Reserve' ? $wert : $this->GetValue('Reserve');
                $solar = $Ident === 'SolarUeberschuss' ? $wert : $this->GetValue('SolarUeberschuss');
                if ($reserve > $solar) {
                    throw new Exception('Die Reserve darf nicht über dem Solarüberschuss liegen (' . $reserve . ' % / ' . $solar . ' %)');
                }
                $this->sende($sn, EcoProto::befehl(96, 112, EcoProto::zahl(1, 100) . EcoProto::zahl(2, $reserve) . EcoProto::zahl(4, $solar), $sn, false));
                return;
            case 'LED':
                $this->sende($sn, EcoProto::befehl(96, 119, EcoProto::zahl(1, 1) . EcoProto::zahl(2, $this->grenze($Value, 10, 100)), $sn, true));
                return;
            default:
                throw new Exception('Nicht schaltbar: ' . $Ident);
        }
    }

    public function ReceiveData(string $JSONString): string
    {
        $d = json_decode($JSONString, true);
        $pdata = hex2bin($d['Pdata'] ?? '');
        if ($d['SN'] !== trim($this->ReadPropertyString('SN')) || $pdata === false) {
            return '';
        }
        if ($d['Weg'] === 'set') {
            $ergebnis = EcoProto::werte($pdata)[1] ?? 0;
            if ($d['Func'] === 96 && in_array($d['Cmd'], [98, 112, 119], true) && is_int($ergebnis) && $ergebnis !== 0) {
                $this->LogMessage('PowerOcean lehnt Befehl ' . $d['Cmd'] . ' ab (Ergebnis ' . $ergebnis . ')', KL_WARNING);
            }
            return '';
        }
        if ($d['Func'] !== 96 || $d['Src'] === 32) {
            return '';
        }
        if ($d['Weg'] === 'push') {
            $this->gehoert();
        }
        switch ($d['Cmd']) {
            case 33:
                // Auf Abfrage kommt ein alter Zwischenspeicher, nur der laufende Strom ist echt.
                if ($d['Weg'] === 'push') {
                    $this->energiestrom($pdata);
                }
                break;
            case 1:
                $this->herzschlag($pdata);
                break;
            case 7:
                $this->akkus($pdata);
                break;
            case 8:
            case 17:
                $this->status(EcoProto::werte($pdata));
                break;
            case 13:
                $this->prozent('SolarUeberschuss', EcoProto::werte($pdata)[10] ?? null);
                break;
            case 3:
                $this->fehler($pdata);
                break;
        }
        return '';
    }

    private function energiestrom(string $pdata): void
    {
        $f = EcoProto::felder($pdata) === null ? [] : EcoProto::werte($pdata);
        if ($f === []) {
            return;
        }
        $w = fn (int $nr): float => round((float) ($f[$nr] ?? 0)) + 0.0; // Nullen lässt die Anlage weg
        $this->setze('Verbrauch', $w(1));
        $this->setze('Netz', $w(2));
        $this->setze('Solar', $w(3));
        $this->setze('Batterie', $w(4));
        if (isset($f[5])) {
            $this->prozent('Ladestand', $f[5]);
        }
        foreach ([1 => 6, 2 => 7, 3 => 9] as $i => $nr) {
            if (isset($f[$nr]) || $this->gibtEs('PV' . $i . 'Spannung')) { // Eingänge kennt das Modul aus dem Herzschlag
                $this->setze('PV' . $i, $w($nr));
            }
        }
        $this->zaehle([
            'SolarEnergie'     => $f[3] ?? 0.0,
            'VerbrauchEnergie' => $f[1] ?? 0.0,
            'Netzbezug'        => max(0.0, $f[2] ?? 0.0),
            'Einspeisung'      => max(0.0, -($f[2] ?? 0.0))
        ], 120);
        $this->kachelAktualisieren();
    }

    // ---- Kachel ----

    public function GetVisualizationTile(): string
    {
        $foto = 'data:image/jpeg;base64,' . base64_encode(file_get_contents(__DIR__ . '/haus.jpg'));
        $daten = json_encode($this->kachelDaten(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        return str_replace('{{FOTO}}', $foto, file_get_contents(__DIR__ . '/kachel.html')) . '<script>zeige(' . $daten . ');</script>';
    }

    private function kachelAktualisieren(): void
    {
        $daten = json_encode($this->kachelDaten());
        if ($daten !== $this->GetBuffer('Kachel')) {
            $this->SetBuffer('Kachel', $daten);
            $this->UpdateVisualizationValue($daten);
        }
    }

    private function kachelDaten(): array
    {
        $heute = $this->heute();
        $werte = $ids = [];
        foreach (self::KACHEL as $name => $ident) {
            $ids[$name] = (int) @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            $werte[$name] = array_key_exists($name, $heute) ? $heute[$name] : ($this->gibtEs($ident) ? $this->GetValue($ident) : null);
        }
        return ['ids' => $ids, 'werte' => $werte, 'nacht' => $this->nacht(time())];
    }

    /** Dunkel ist es außerhalb der bürgerlichen Dämmerung am Standort von Symcon. */
    private function nacht(int $jetzt): bool
    {
        $standort = IPS_GetInstanceListByModuleID(self::STANDORT)[0] ?? 0;
        $ort = $standort === 0 ? null : json_decode((string) IPS_GetProperty($standort, 'Location'), true);
        if (!isset($ort['latitude'], $ort['longitude'])) {
            return false;
        }
        $sonne = date_sun_info($jetzt, (float) $ort['latitude'], (float) $ort['longitude']);
        $von = $sonne['civil_twilight_begin'];
        $bis = $sonne['civil_twilight_end'];
        return is_int($von) && is_int($bis) && ($jetzt < $von || $jetzt > $bis);
    }

    /** Energien seit Mitternacht aus dem Archiv, höchstens einmal pro Minute gelesen. Netto = Bezug − Einspeisung. */
    private function heute(): array
    {
        $jetzt = time();
        $stand = json_decode($this->GetBuffer('Heute'), true) ?: [];
        if (($stand['tag'] ?? '') !== date('Y-m-d', $jetzt) || $jetzt - $stand['zeit'] >= 60) {
            $bezug = $this->tagessumme('Netzbezug', $jetzt);
            $einspeisung = $this->tagessumme('Einspeisung', $jetzt);
            $stand = ['tag' => date('Y-m-d', $jetzt), 'zeit' => $jetzt, 'werte' => [
                'solarHeute'     => $this->tagessumme('SolarEnergie', $jetzt),
                'verbrauchHeute' => $this->tagessumme('VerbrauchEnergie', $jetzt),
                'nettoHeute'     => $bezug === null || $einspeisung === null ? null : round($bezug - $einspeisung, 2)
            ]];
            $this->SetBuffer('Heute', json_encode($stand));
        }
        return $stand['werte'];
    }

    /** Zuwachs eines Zählers seit Mitternacht, null ohne Aufzeichnung als Zähler. */
    private function tagessumme(string $ident, int $jetzt): ?float
    {
        $archiv = IPS_GetInstanceListByModuleID(self::ARCHIV)[0] ?? 0;
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($archiv === 0 || $id === false || !AC_GetLoggingStatus($archiv, $id) || AC_GetAggregationType($archiv, $id) !== 1) {
            return null;
        }
        $tage = @AC_GetAggregatedValues($archiv, $id, 1, strtotime('today', $jetzt), $jetzt, 0);
        return is_array($tage) ? round(array_sum(array_column($tage, 'Avg')), 2) : null; // kurz nach Mitternacht noch leer = 0
    }

    private function herzschlag(string $pdata): void
    {
        $f = EcoProto::werte($pdata);
        if (isset($f[11])) {
            $this->setze('Frequenz', round($f[11], 2));
        }
        if (isset($f[81])) {
            $this->setze('Temperatur', round($f[81], 1));
        }
        $this->setze('Arbeitsmodus', isset(self::MODI[$f[108] ?? -1]) ? $f[108] : null);
        foreach ([1 => 12, 2 => 13, 3 => 14] as $i => $nr) {
            if (is_string($f[$nr] ?? null)) {
                $l = EcoProto::werte($f[$nr]);
                $this->setze('L' . $i . 'Spannung', round($l[1] ?? 0, 1));
                $this->setze('L' . $i . 'Strom', round($l[2] ?? 0, 2));
                $this->setze('L' . $i . 'Leistung', round($l[3] ?? 0));
            }
        }
        $zaehler = EcoProto::unter($pdata, 30);
        if ($zaehler !== []) {
            $watt = array_slice($this->floats($zaehler[0], 3), 0, 3);
            // Ohne eigenen Zähler stehen hier nur Nullen
            foreach (array_filter($watt) !== [] || $this->gibtEs('Netz1') ? $watt : [] as $i => $w) {
                $this->setze('Netz' . ($i + 1), round($w) + 0.0);
            }
        }
        $i = 0;
        foreach (EcoProto::unter($pdata, 31) as $mppt) {
            foreach (EcoProto::unter($mppt, 1) as $pv) {
                if (++$i > 3) {
                    break 2;
                }
                $l = EcoProto::werte($pv);
                $this->setze('PV' . $i . 'Spannung', round($l[1] ?? 0, 1));
                $this->setze('PV' . $i . 'Strom', round($l[2] ?? 0, 2));
            }
        }
    }

    /** Wiederholtes Float-Feld, gepackt oder einzeln. */
    private function floats(string $daten, int $feld): array
    {
        $aus = [];
        foreach (EcoProto::felder($daten) ?? [] as [$nr, $typ, $wert]) {
            if ($nr === $feld) {
                $aus = array_merge($aus, $typ === 2 ? array_values(unpack('g*', $wert) ?: []) : [(float) $wert]);
            }
        }
        return $aus;
    }

    private function akkus(string $pdata): void
    {
        $bekannt = json_decode($this->ReadAttributeString('Akkus'), true) ?: [];
        $rest = $anzahl = 0;
        foreach (EcoProto::unter($pdata, 1) as $meldung) {
            $f = EcoProto::werte($meldung);
            $sn = is_string($f[16] ?? null) ? $f[16] : '';
            if (preg_match('/^\w{8,32}$/', $sn) !== 1) {
                continue;
            }
            $nr = array_search($sn, $bekannt, true);
            if ($nr === false) {
                $bekannt[] = $sn;
                $nr = array_key_last($bekannt);
                $this->WriteAttributeString('Akkus', json_encode($bekannt));
            }
            $a = 'Akku' . ($nr + 1);
            $anzahl++;
            $rest += $f[54] ?? 0;
            $rund = function (string $ident, int $feld, int $stellen, float $teiler = 1) use ($a, $f): void {
                if (isset($f[$feld])) {
                    $this->setze($a . $ident, round($f[$feld] / $teiler, $stellen));
                }
            };
            $rund('Leistung', 1, 0);
            $this->prozent($a . 'Ladestand', round((float) ($f[38] ?? $f[2] ?? -1), 1));
            $this->prozent($a . 'Gesundheit', round((float) ($f[39] ?? $f[3] ?? -1), 1));
            $rund('Rest', 54, 2, 1000);
            $rund('Spannung', 9, 1);
            $rund('Strom', 10, 2);
            $rund('TempMax', 30, 1);
            $rund('TempMin', 31, 1);
            $rund('TempMOS', 32, 1);
            $rund('ZelleMax', 6, 0);
            $rund('ZelleMin', 7, 0);
            $this->setze($a . 'Zyklen', $f[17] ?? null);
            $this->energie($a . 'Geladen', $f[65] ?? null);
            $this->energie($a . 'Entladen', $f[66] ?? null);
            $this->setze($a . 'Fehler', $f[13] ?? null);
        }
        // Die Anlage meldet im Herzschlag 0 für beides, deshalb aus den Akkus
        if ($anzahl === count($bekannt) && $rest > 0) {
            $this->setze('Restenergie', round($rest / 1000, 2));
        }
        $this->setze('AkkuAnzahl', $anzahl > 0 ? $anzahl : null);
    }

    private function energie(string $ident, mixed $wh): void
    {
        if (is_int($wh) && $wh > 0 && $wh !== self::PLATZHALTER) {
            $this->setze($ident, $wh / 1000);
        }
    }

    private function status(array $f): void
    {
        $this->setze('Netzstatus', in_array($f[2] ?? -1, [0, 1], true) ? $f[2] : null);
        $this->setze('Arbeitsmodus', isset(self::MODI[$f[3] ?? -1]) ? $f[3] : null);
        $this->setze('BatterieZustand', in_array($f[5] ?? -1, [0, 1, 2], true) ? $f[5] : null);
        $this->prozent('Ladegrenze', $f[11] ?? null);
        $this->prozent('Reserve', $f[12] ?? null);
        $this->prozent('SolarUeberschuss', $f[352] ?? null);
        $this->energie('Geladen', $f[13] ?? null);
        $this->energie('Entladen', $f[14] ?? null);
        $this->setze('Einspeisemodus', in_array($f[16] ?? -1, [0, 1, 2, 3], true) ? $f[16] : null);
        $this->setze('Einspeisegrenze', ($f[18] ?? self::PLATZHALTER) !== self::PLATZHALTER ? $f[18] : null);
        $this->setze('FehlerAC', $f[22] ?? null);
        $this->setze('FehlerDC', $f[23] ?? null);
        $this->prozent('LED', $f[152] ?? null);
        $this->setze('Betriebszustand', ($f[205] ?? 99) <= 9 ? $f[205] : null);
    }

    private function fehler(string $pdata): void
    {
        $texte = [];
        foreach ([1 => 'Steuerung', 2 => 'Wechselrichter', 3 => 'Akku'] as $feld => $name) {
            foreach (EcoProto::unter($pdata, $feld) as $teil) {
                $codes = [];
                foreach (EcoProto::felder($teil) ?? [] as [$nr, $typ, $wert]) {
                    if ($nr !== 2) {
                        continue;
                    }
                    if ($typ === 0) {
                        $codes[] = $wert;
                    } else {
                        // gepackte Liste: als Feld 1 einzeln lesen
                        for ($rest = $wert; $rest !== '';) {
                            preg_match('/^[\x80-\xFF]*[\x00-\x7F]/', $rest, $t);
                            if ($t === []) {
                                break;
                            }
                            $codes[] = EcoProto::werte("\x08" . $t[0])[1] ?? 0;
                            $rest = substr($rest, strlen($t[0]));
                        }
                    }
                }
                $codes = array_filter($codes);
                if ($codes !== []) {
                    $texte[] = $name . ' ' . implode(', ', $codes);
                }
            }
        }
        $this->setze('Fehlercodes', $texte === [] ? 'keine' : implode('; ', $texte));
    }
}
