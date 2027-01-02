<?php

declare(strict_types=1);

/**
 * Kleiner Nachbau von Symcon für die EcoFlow-Module: Client Socket, Datenfluss, Variablen, Puffer.
 * Die EcoFlow-Cloud spielt der Test selbst. Aufruf: php tests/test.php
 */

const IPS_KERNELMESSAGE = 10100;
const KR_READY = 10103;
const FM_CONNECT = 11101;
const FM_DISCONNECT = 11102;
const IM_CHANGESTATUS = 10505;
const KL_WARNING = 10204;
const KL_ERROR = 10206;

set_error_handler(function (int $nr, string $text, string $datei, int $zeile): bool {
    if ((error_reporting() & $nr) === 0) {
        return true;
    }
    throw new ErrorException($text, 0, $nr, $datei, $zeile);
});

final class Sym
{
    public static array $vars = [];     // Instanz => Ident => Wert
    public static array $module = [];   // Instanz => Objekt
    public static array $eltern = [];
    public static array $status = [];
    public static array $props = [];
    public static array $gesendet = []; // an den Socket
    public static array $log = [];
    public static int $id = 10000;
    public static array $archiv = [];  // Tageswerte
    public static int $archivAufrufe = 0;
    public static array $kachel = [];  // an die Visualisierung
    public static ?Closure $beiOeffnen = null;
}

function IPS_GetKernelRunlevel(): int { return KR_READY; }
function IPS_GetInstance(int $id): array { return ['ConnectionID' => Sym::$eltern[$id] ?? 0, 'InstanceStatus' => Sym::$status[$id] ?? 0]; }
function IPS_InstanceExists(int $id): bool { return isset(Sym::$status[$id]); }
function IPS_GetProperty(int $id, string $n): mixed { return Sym::$props[$id][$n]; }
function IPS_SetProperty(int $id, string $n, mixed $w): bool { Sym::$props[$id][$n] = $w; return true; }
function IPS_ApplyChanges(int $id): bool { Sym::$status[$id] = Sym::$props[$id]['Open'] ? 102 : 104; return true; }
function IPS_SemaphoreEnter(string $n, int $ms): bool { return true; }
function IPS_SemaphoreLeave(string $n): bool { return true; }
function IPS_GetObjectIDByIdent(string $ident, int $eltern): int|false { return isset(Sym::$vars[$eltern][$ident]) ? 1 : false; }

function IPS_GetInstanceListByModuleID(string $guid): array { return [1]; }
function AC_GetLoggingStatus(int $a, int $id): bool { return true; }
function AC_GetAggregationType(int $a, int $id): int { return 1; }
function AC_GetAggregatedValues(int $a, int $id, int $stufe, int $von, int $bis, int $max): array|false
{
    Sym::$archivAufrufe++;
    return $von === strtotime('today') ? Sym::$archiv : false;
}

class IPSModuleStrict
{
    public int $InstanceID;
    private array $puffer = [];
    private array $attribute = [];
    private array $timer = [];
    public array $aktionen = [];
    public string $filter = '.*';

    public function __construct()
    {
        $this->InstanceID = ++Sym::$id;
        Sym::$module[$this->InstanceID] = $this;
        Sym::$vars[$this->InstanceID] = [];
        $this->Create();
    }
    public function Create(): void {}
    public function ApplyChanges(): void {}
    protected function RegisterPropertyString(string $n, string $w): void { Sym::$props[$this->InstanceID][$n] = $w; }
    protected function RegisterPropertyBoolean(string $n, bool $w): void { Sym::$props[$this->InstanceID][$n] = $w; }
    protected function ReadPropertyString(string $n): string { return Sym::$props[$this->InstanceID][$n]; }
    protected function ReadPropertyBoolean(string $n): bool { return Sym::$props[$this->InstanceID][$n]; }
    protected function RegisterAttributeString(string $n, string $w): void { $this->attribute[$n] = $w; }
    protected function RegisterAttributeInteger(string $n, int $w): void { $this->attribute[$n] = $w; }
    protected function ReadAttributeString(string $n): string { return $this->attribute[$n]; }
    protected function ReadAttributeInteger(string $n): int { return $this->attribute[$n]; }
    protected function WriteAttributeString(string $n, string $w): void { $this->attribute[$n] = $w; }
    protected function WriteAttributeInteger(string $n, int $w): void { $this->attribute[$n] = $w; }
    protected function RegisterTimer(string $n, int $ms, string $s): void { $this->timer[$n] = $ms; }
    protected function SetTimerInterval(string $n, int $ms): void { $this->timer[$n] = $ms; }
    public function Timer(string $n): int { return $this->timer[$n]; }
    private function v(string $i, mixed $w, array|string $d = ''): bool { foreach (['MIN', 'MAX', 'STEP_SIZE'] as $g) { if (isset($d[$g]) && gettype($d[$g]) !== gettype($w)) { throw new Exception("$i: $g hat falschen Typ"); } } if (isset(Sym::$vars[$this->InstanceID][$i])) { return false; } Sym::$vars[$this->InstanceID][$i] = $w; return true; }
    protected function RegisterVariableBoolean(string $i, string $n, array|string $d, int $p): bool { return $this->v($i, false); }
    protected function RegisterVariableInteger(string $i, string $n, array|string $d, int $p): bool { return $this->v($i, 0, $d); }
    protected function RegisterVariableFloat(string $i, string $n, array|string $d, int $p): bool { return $this->v($i, 0.0, $d); }
    protected function RegisterVariableString(string $i, string $n, array|string $d, int $p): bool { return $this->v($i, ''); }
    protected function EnableAction(string $i): bool { $this->aktionen[$i] = true; return true; }
    protected function GetValue(string $i): mixed { return Sym::$vars[$this->InstanceID][$i]; }
    protected function SetValue(string $i, mixed $w): bool
    {
        if (gettype(Sym::$vars[$this->InstanceID][$i]) !== gettype($w)) {
            throw new Exception("$i: falscher Typ " . gettype($w));
        }
        Sym::$vars[$this->InstanceID][$i] = $w;
        return true;
    }
    protected function GetBuffer(string $n): string { return $this->puffer[$n] ?? ''; }
    protected function SetBuffer(string $n, string $w): void { $this->puffer[$n] = $w; }
    public function P(string $n, ?string $w = null): string { if ($w !== null) { $this->puffer[$n] = $w; } return $this->puffer[$n] ?? ''; }
    protected function SetVisualizationType(int $t): void {}
    protected function UpdateVisualizationValue(string $w): void { Sym::$kachel[] = json_decode($w, true); }
    protected function RegisterMessage(int $s, int $m): void {}
    protected function UnregisterMessage(int $s, int $m): void {}
    protected function GetMessageList(): array { return []; }
    protected function SetStatus(int $s): void { Sym::$status[$this->InstanceID] = $s; }
    protected function SetReceiveDataFilter(string $f): void { $this->filter = $f; }
    protected function LogMessage(string $t, int $a): void { Sym::$log[] = $t; }
    protected function UpdateFormField(string $a, string $b, mixed $c): void {}
    protected function HasActiveParent(): bool { return true; }
    protected function SendDataToParent(string $json): string
    {
        $eltern = Sym::$eltern[$this->InstanceID];
        if (isset(Sym::$module[$eltern])) {
            return Sym::$module[$eltern]->ForwardData($json);
        }
        Sym::$gesendet[] = hex2bin(json_decode($json, true)['Buffer']);
        return '';
    }
    protected function SendDataToChildren(string $json): array
    {
        foreach (Sym::$eltern as $kind => $eltern) {
            if ($eltern === $this->InstanceID && preg_match('~^' . Sym::$module[$kind]->filter . '$~', $json) === 1) {
                Sym::$module[$kind]->ReceiveData($json);
            }
        }
        return [];
    }
}

require __DIR__ . '/../EcoFlowKonto/module.php';
require __DIR__ . '/../EcoFlowPowerOcean/module.php';
require __DIR__ . '/../EcoFlowLadestation/module.php';
require __DIR__ . '/../EcoFlowSteckdose/module.php';

class TestKonto extends EcoFlowKonto
{
    public array $antworten = [];
    public array $aufrufe = [];
    protected function hole(string $pfad, ?string $token, ?array $daten = null): array
    {
        $this->aufrufe[] = $pfad;
        foreach ($this->antworten as $anfang => $antwort) {
            if (str_starts_with($pfad, $anfang)) {
                return $antwort;
            }
        }
        throw new Exception('nicht erreichbar');
    }
}

class TestOcean extends EcoFlowPowerOcean
{
    public float $uhr = 1000000.0;
    protected function zeit(): float { return $this->uhr; }
}

$fehler = 0;
$anzahl = 0;
function gleich(mixed $ist, mixed $soll, string $was): void
{
    global $fehler, $anzahl;
    $anzahl++;
    $ok = is_float($soll) && is_numeric($ist) ? abs($ist - $soll) < 0.0011 : $ist === $soll;
    if (!$ok) {
        $fehler++;
        echo "FEHLER $was: " . var_export($ist, true) . ' statt ' . var_export($soll, true) . "\n";
    }
}
function wirft(Closure $f, string $was): void
{
    try {
        $f();
        gleich('nichts', 'Ausnahme', $was);
    } catch (Exception $e) {
        gleich(true, true, $was);
    }
}
function w(object $m, string $ident): mixed { return Sym::$vars[$m->InstanceID][$ident] ?? null; }

$OCEAN = 'R372XXXXXXXXXXXX';
$DOSE = 'HW52XXXXXXXXXXXX';
$EINS = str_repeat('X', 16);
$ZWEI = 'C376XXXXXXXXXXXX';
$auf = json_decode(file_get_contents(__DIR__ . '/aufzeichnungen.json'), true);

// ---- Protobuf ----
gleich(EcoProto::werte(EcoProto::zahl(3, -5))[3], -5, 'negative Zahl');
gleich(EcoProto::werte(EcoProto::zahl(3, 4294967295))[3], 4294967295, 'große Zahl');
gleich(EcoProto::werte(EcoProto::float32(2, -12.5))[2], -12.5, 'Float');
gleich(EcoProto::felder("\x0a\x05ab"), null, 'abgeschnitten');
gleich(EcoProto::felder(str_repeat("\xff", 12)), null, 'zu lange Zahl');
// Umschlag Byte für Byte wie die App: Start der PowerPulse 1, nur die Laufnummer ist anders.
$app = EcoProto::unter(hex2bin($auf['pp1'][0]['hex']), 1)[0];
$wir = EcoProto::unter(EcoProto::befehl(209, 100, EcoProto::bytes(1, $EINS) . EcoProto::zahl(2, 2), $EINS, true), 1)[0];
$ohne = fn (string $k): array => array_values(array_filter(EcoProto::felder($k), fn (array $f): bool => $f[0] !== 14));
gleich($ohne($wir), $ohne($app), 'Umschlag PowerPulse 1');

// ---- MQTT ----
$lang = EcoMqtt::publish('/app/x', str_repeat('a', 300));
$puffer = substr($lang, 0, 2);
gleich(EcoMqtt::pakete($puffer), [], 'halbes Paket bleibt liegen');
$puffer .= substr($lang, 2) . EcoMqtt::ping();
$p = EcoMqtt::pakete($puffer);
gleich(count($p), 2, 'zwei Pakete');
gleich(EcoMqtt::nachricht($p[0]), ['thema' => '/app/x', 'daten' => str_repeat('a', 300), 'id' => 0], 'Nachricht');
$puffer = "\x30\xff\xff\xff\xff\x01";
gleich(EcoMqtt::pakete($puffer), null, 'unlesbar');

// ---- Konto ----
$socket = 500;
Sym::$status[$socket] = 104;
Sym::$props[$socket] = ['Open' => false];
$k = new TestKonto();
Sym::$eltern[$k->InstanceID] = $socket;
$k->ApplyChanges();
gleich(Sym::$status[$k->InstanceID], 104, 'ohne Zugang aus');
IPS_SetProperty($k->InstanceID, 'EMail', 'a@b');
IPS_SetProperty($k->InstanceID, 'Passwort', 'geheim');
$k->antworten = ['/auth/login' => ['code' => '2026', 'message' => 'falsch']];
$k->ApplyChanges();
for ($i = 0; $i < 3; $i++) {
    $k->P('Naechster', '0');
    $k->RequestAction('Takt', 0);
}
gleich(Sym::$status[$k->InstanceID], 201, 'falsches Passwort: Schluss nach drei Versuchen');
gleich($k->Timer('Takt'), 0, 'kein weiterer Versuch');
gleich(str_contains(implode(Sym::$log), 'geheim'), false, 'Passwort nicht im Log');

$k->antworten = [
    '/auth/login'          => ['code' => '0', 'data' => ['token' => 'T', 'user' => ['userId' => 77]]],
    '/iot-auth/app/cert'   => ['code' => '0', 'data' => ['certificateAccount' => 'ka', 'certificatePassword' => 'kp', 'url' => 'mqtt-e.ecoflow.com', 'port' => '8883']],
    '/iot-service/user/de' => ['code' => '0', 'data' => ['bound' => [$OCEAN => ['sn' => $OCEAN, 'productName' => 'PowerOcean Plus', 'online' => 1]], 'share' => ['g' => [['sn' => $DOSE, 'deviceName' => 'Dose'], ['sn' => $ZWEI]]]]]
];
$k->ApplyChanges();
$k->RequestAction('Takt', 0);
gleich(Sym::$props[$socket]['Host'], 'mqtt-e.ecoflow.com', 'Broker');
gleich(Sym::$props[$socket]['VerifyPeer'], true, 'Zertifikat wird geprüft');
gleich(count(Sym::$gesendet), 1, 'einmal CONNECT');
gleich(ord(Sym::$gesendet[0][0]), 0x10, 'CONNECT');
gleich(array_column(json_decode($k->Geraete(), true), 'Art'), ['PowerOcean', 'Steckdose', 'Ladestation'], 'Geräteliste');
Sym::$gesendet = [];
$k->ReceiveData(json_encode(['Buffer' => '20020000']));
gleich(w($k, 'Verbunden'), true, 'verbunden');
gleich(ord(Sym::$gesendet[0][0]), 0x82, 'SUBSCRIBE zuerst');
gleich(substr_count(implode(Sym::$gesendet), '/thing/property/set' . "\x0a"), 1, 'nur der Datenstrom des PowerOcean per set');

$ein = function (string $sn, string $weg, string $daten) use ($k): void {
    $thema = $weg === 'push' ? '/app/device/property/' . $sn : "/app/77/$sn/thing/property/{$weg}_reply";
    $paket = bin2hex(EcoMqtt::publish($thema, $daten));
    foreach (str_split($paket, 40) as $stueck) { // wie im Netz in Stücken
        $k->ReceiveData(json_encode(['Buffer' => $stueck]));
    }
};
$meldung = fn (int $func, int $cmd, string $pdata, int $src = 96): string => EcoProto::bytes(1, EcoProto::bytes(1, $pdata) . EcoProto::zahl(2, $src) . EcoProto::zahl(8, $func) . EcoProto::zahl(9, $cmd));

// ---- PowerOcean ----
Sym::$props[1]['Location'] = '{"latitude":52.5,"longitude":13.4}'; // Standort
$o = new TestOcean();
Sym::$eltern[$o->InstanceID] = $k->InstanceID;
IPS_SetProperty($o->InstanceID, 'SN', $OCEAN);
$o->ApplyChanges();
$strom = fn (float $haus, float $netz, float $solar, float $akku): string => $meldung(96, 33, EcoProto::float32(1, $haus)
    . ($netz == 0 ? '' : EcoProto::float32(2, $netz)) . EcoProto::float32(3, $solar) . EcoProto::float32(4, $akku) . EcoProto::zahl(5, 55));
$ein($OCEAN, 'get', $strom(1, 2, 3, 4));
gleich(w($o, 'Solar'), null, 'alter Zwischenspeicher zählt nicht');
$ein($OCEAN, 'push', $strom(1000, -2000, 3600, 600));
gleich(w($o, 'Netz'), -2000.0, 'Einspeisung negativ');
gleich(w($o, 'Ladestand'), 55, 'Ladestand');
gleich(w($o, 'Erreichbar'), true, 'erreichbar');
$o->uhr += 100;
$ein($OCEAN, 'push', $strom(1000, 0, 3600, 600));
gleich(w($o, 'SolarEnergie'), 0.1, 'Solarenergie 3600 W x 100 s');
gleich(w($o, 'Einspeisung'), 0.0556, 'Einspeisung gezählt');
gleich(w($o, 'Netzbezug'), 0.0, 'kein Bezug');
gleich(w($o, 'Netz'), 0.0, 'weggelassene Null');
$o->uhr += 1000;
$ein($OCEAN, 'push', $strom(1000, 0, 3600, 600));
gleich(w($o, 'SolarEnergie'), 0.1, 'Lücke zählt nicht');

// Kachel
$werte = fn (): array => end(Sym::$kachel)['werte'];
gleich([$werte()['solar'], $werte()['netz'], $werte()['batterie'], $werte()['ladestand']], [3600, 0, 600, 55], 'Kachel: Momentanwerte');
gleich([$werte()['solarHeute'], $werte()['nettoHeute']], [0, 0], 'Kachel: kurz nach Mitternacht null');
$anzahlKachel = count(Sym::$kachel);
$aufrufe = Sym::$archivAufrufe;
$ein($OCEAN, 'push', $strom(1000, 0, 3600, 600));
gleich([count(Sym::$kachel), Sym::$archivAufrufe], [$anzahlKachel, $aufrufe], 'Kachel: nichts Neues, kein Archivzugriff');
Sym::$archiv = [['Avg' => 3.7883]];
$o->P('Heute', json_encode(['zeit' => time() - 61] + json_decode($o->P('Heute'), true)));
$ein($OCEAN, 'push', $strom(1000, 0, 3600, 600));
gleich([$werte()['solarHeute'], $werte()['verbrauchHeute'], $werte()['nettoHeute']], [3.79, 3.79, 0], 'Kachel: Tageswerte, Netto = Bezug − Einspeisung');
$o->P('Heute', json_encode(['tag' => '2000-01-01'] + json_decode($o->P('Heute'), true)));
$aufrufe = Sym::$archivAufrufe;
$html = $o->GetVisualizationTile();
gleich(Sym::$archivAufrufe > $aufrufe, true, 'Kachel: neuer Tag liest neu');
gleich([substr_count($html, '<script>zeige({'), substr_count($html, '{{FOTO}}')], [1, 0], 'Kachel: Anfangswerte und Foto');
$nacht = new ReflectionMethod(EcoFlowPowerOcean::class, 'nacht');
gleich(array_map(fn ($h) => $nacht->invoke($o, gmmktime($h, 0, 0, 1, 2, 2027)), [3, 12, 22]), [true, false, true], 'Kachel: Nacht im Januar');

$ein($OCEAN, 'get', $meldung(96, 8, hex2bin($auf['ems'])));
gleich(w($o, 'Reserve'), 30, 'Reserve aus echter Meldung');
gleich(w($o, 'SolarUeberschuss'), 100, 'Solarüberschuss aus echter Meldung');
gleich(w($o, 'Einspeisegrenze'), 7200, 'Einspeisegrenze aus echter Meldung');
$akku = fn (string $sn, int $soc): string => EcoProto::bytes(1, EcoProto::float32(1, -250.4) . EcoProto::zahl(2, $soc) . EcoProto::bytes(16, $sn) . EcoProto::float32(54, 1230.0) . EcoProto::zahl(65, 123456) . EcoProto::zahl(66, 4294967295));
$ein($OCEAN, 'push', $meldung(96, 7, $akku('AKKU00000001', 40) . $akku('AKKU00000002', 41)));
$ein($OCEAN, 'push', $meldung(96, 7, $akku('AKKU00000002', 42)));
gleich([w($o, 'Akku1Ladestand'), w($o, 'Akku2Ladestand')], [40.0, 42.0], 'Akkus bleiben auseinander');
gleich([w($o, 'Restenergie'), w($o, 'AkkuAnzahl')], [2.46, 1], 'Restenergie nur aus vollständiger Meldung');
gleich(w($o, 'Akku1Leistung'), -250.0, 'Akkuleistung');
gleich(w($o, 'Akku1Geladen'), 123.456, 'Akku geladen');
gleich(w($o, 'Akku1Entladen'), null, 'Platzhalter zählt nicht');
$ein($OCEAN, 'push', $meldung(96, 1, EcoProto::float32(1, 5120.0) . EcoProto::float32(11, 50.01) . EcoProto::bytes(12, EcoProto::float32(1, 231.2) . EcoProto::float32(3, -100.0))
    . EcoProto::bytes(30, EcoProto::zahl(1, 1) . EcoProto::bytes(3, pack('g*', 1.0, 2.0, 3.0, 6.0))) . EcoProto::bytes(31, EcoProto::bytes(1, EcoProto::float32(1, 600.0)) . EcoProto::bytes(1, EcoProto::float32(1, 500.0)))));
gleich([w($o, 'L1Spannung'), w($o, 'Netz3'), w($o, 'PV2Spannung')], [231.2, 3.0, 500.0], 'Herzschlag');
$ein($OCEAN, 'push', $meldung(96, 3, EcoProto::bytes(2, EcoProto::bytes(2, EcoProto::varint(300) . EcoProto::varint(7)))));
gleich(w($o, 'Fehlercodes'), 'Wechselrichter 300, 7', 'Fehlercodes');

// Schalten gesperrt, dann erlaubt
wirft(fn () => $o->RequestAction('Reserve', 20), 'Schalten ist gesperrt');
IPS_SetProperty($k->InstanceID, 'Schalten', true);
Sym::$gesendet = [];
$o->RequestAction('Reserve', 20);
$puffer = Sym::$gesendet[0];
$n = EcoMqtt::nachricht(EcoMqtt::pakete($puffer)[0]);
gleich($n['thema'], "/app/77/$OCEAN/thing/property/set", 'Thema');
$m = EcoProto::meldungen($n['daten'])[0];
gleich([$m['func'], $m['cmd'], EcoProto::werte($m['pdata'])], [96, 112, [1 => 100, 2 => 20, 4 => 100]], 'Reserve-Befehl');
gleich(w($o, 'Reserve'), 30, 'Wert ändert sich erst mit der Rückmeldung');
$ein($OCEAN, 'push', $meldung(96, 8, EcoProto::zahl(12, 20)));
gleich(w($o, 'Reserve'), 20, 'Rückmeldung');
wirft(fn () => $o->RequestAction('Arbeitsmodus', 1), 'Zeittarif nicht schaltbar');
wirft(fn () => $o->RequestAction('Reserve', 101), 'Reserve über 100');

// ---- Steckdose ----
$s = new EcoFlowSteckdose();
Sym::$eltern[$s->InstanceID] = $k->InstanceID;
IPS_SetProperty($s->InstanceID, 'SN', $DOSE);
$s->ApplyChanges();
// echte Meldung, 145 W
$ein($DOSE, 'push', hex2bin('0a4c0a2150aa0b7084079002d6f4ffffffffffffff01e002e2dab3ce06e802901cf002901c10351820200128014002480150215801800103880103ca0110485735325a4448345346365738353936'));
gleich(w($s, 'Leistung'), 145.0, 'Steckdose Leistung');
gleich(w($s, 'Schalter'), null, 'Schalter noch unbekannt');
$ein($DOSE, 'push', $meldung(2, 1, EcoProto::zahl(11, 0) . EcoProto::zahl(9, 0) . EcoProto::zahl(12, 1023), 53));
gleich([w($s, 'Strom'), w($s, 'Spannung')], [0.0, null], 'Strom aus, Spannung 0 ignoriert');
gleich([w($s, 'Schalter'), w($s, 'Leistung'), w($s, 'LED')], [false, 0.0, 100], 'Steckdose aus');
Sym::$gesendet = [];
$s->RequestAction('Schalter', true);
$puffer = Sym::$gesendet[0];
$m = EcoProto::meldungen(EcoMqtt::nachricht(EcoMqtt::pakete($puffer)[0])['daten'])[0];
gleich([$m['func'], $m['cmd'], EcoProto::werte($m['pdata'])], [2, 129, [1 => 1]], 'Steckdose ein');

// ---- PowerPulse 1, echte Aufzeichnung ----
$l = new EcoFlowLadestation();
Sym::$eltern[$l->InstanceID] = $k->InstanceID;
IPS_SetProperty($l->InstanceID, 'SN', $EINS);
IPS_SetProperty($l->InstanceID, 'PowerOcean', $OCEAN);
$l->ApplyChanges();
$soll = ['report_status_4_after_start_1' => 4, 'report_status_6_after_stop_1' => 6, 'report_status_4_after_start_2' => 4];
foreach ($auf['pp1'] as $f) {
    if ($f['topic'] === 'set') {
        continue;
    }
    $ein($OCEAN, $f['topic'] === 'set_reply' ? 'set' : 'push', hex2bin($f['hex']));
    if (isset($soll[$f['label']])) {
        gleich(w($l, 'Status'), $soll[$f['label']], $f['label']);
    }
}
gleich(w($l, 'Modus'), 2, 'PowerPulse 1 im Solarmodus');
gleich(w($l, 'Erreichbar'), true, 'PowerPulse 1 erreichbar');
gleich(array_column(json_decode($k->Geraete(), true), 'SN'), [$OCEAN, $DOSE, $ZWEI, $EINS], 'PowerPulse 1 in der Geräteliste');
wirft(fn () => $l->RequestAction('Maximalstrom', 10), 'PowerPulse 1 hat keinen Maximalstrom');

// ---- PowerPulse 2, echte Aufzeichnung ----
$z = new EcoFlowLadestation();
Sym::$eltern[$z->InstanceID] = $k->InstanceID;
IPS_SetProperty($z->InstanceID, 'SN', $ZWEI);
IPS_SetProperty($z->InstanceID, 'PowerOcean', $OCEAN);
$z->ApplyChanges();
foreach ($auf['pp2'] as $f) {
    $ein($ZWEI, 'push', hex2bin($f['hex']));
}
gleich(w($z, 'Maximalstrom'), 16.0, 'PowerPulse 2 Maximalstrom');
gleich(w($z, 'Spannung1') > 220 && w($z, 'Spannung1') < 245, true, 'PowerPulse 2 Spannung');
wirft(fn () => $z->RequestAction('Laden', true), 'ohne Adresse kein Befehl');
$ein($OCEAN, 'push', $meldung(241, 33, EcoProto::bytes(1, EcoProto::bytes(1, EcoProto::zahl(1, 215) . EcoProto::bytes(2, $ZWEI)) . EcoProto::float32(2, 7400.4))));
gleich(w($z, 'Leistung'), 7400.0, 'Leistung über den PowerOcean');
Sym::$gesendet = [];
$z->RequestAction('Maximalstrom', 10.0);
$puffer = Sym::$gesendet[0];
$m = EcoProto::meldungen(EcoMqtt::nachricht(EcoMqtt::pakete($puffer)[0])['daten'])[0];
gleich([$m['cmd'], EcoProto::werte(EcoProto::werte($m['pdata'])[4])], [102, [3 => 100]], 'Maximalstrom 10 A');

// ---- Verbindung weg ----
$k->P('LetzteMeldung', (string) (time() - 400));
$k->RequestAction('Takt', 0);
gleich(w($k, 'Verbunden'), false, 'Stille: neu verbinden');
gleich(Sym::$props[$socket]['Open'], false, 'Socket zu');
wirft(fn () => $s->RequestAction('Schalter', false), 'ohne Verbindung kein Befehl');
$vorher = count($k->aufrufe);
$k->P('Naechster', '0');
$k->RequestAction('Takt', 0);
gleich(count($k->aufrufe), $vorher, 'Wiederverbinden ohne neue Anmeldung');

if (in_array('-v', $argv, true)) {
    foreach ([$o, $l, $z, $s] as $m) {
        echo get_class($m) . ' ' . json_encode(Sym::$vars[$m->InstanceID], JSON_UNESCAPED_UNICODE) . "\n";
    }
    print_r(Sym::$log);
}
echo $fehler === 0 ? "Alle $anzahl Prüfungen bestanden.\n" : "$fehler von $anzahl Prüfungen fehlgeschlagen.\n";
exit($fehler === 0 ? 0 : 1);
