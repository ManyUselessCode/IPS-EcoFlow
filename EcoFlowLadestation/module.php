<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EcoGeraet.php';

/**
 * EcoFlow PowerPulse. Zwei Bauarten:
 * - PowerPulse 1 (C10…, AC31…): meldet sich nur über den PowerOcean (209/8), Befehle 209/99 und 209/100.
 * - PowerPulse 2 (C37…): eigene Meldungen (2/33, 2/34, 241/44) und über den PowerOcean (241/3, 241/33),
 *   Befehle 241/100 und 241/102 über den PowerOcean.
 */
class EcoFlowLadestation extends IPSModuleStrict
{
    use EcoGeraet;

    private const STATUS = [0 => '-', 1 => 'Frei', 2 => 'Vorbereitung', 3 => 'Lädt', 4 => 'Pause (Ladestation)', 5 => 'Pause (Auto)', 6 => 'Fertig', 9 => 'Fehler'];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('SN', '');
        $this->RegisterPropertyString('PowerOcean', '');
        $this->RegisterAttributeInteger('Adresse', 0);
        $this->erstelle();
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $sns = array_filter([$this->sn(), $this->ocean()], fn (string $sn): bool => $sn !== '');
        $this->SetReceiveDataFilter('.*"SN":"(' . ($sns === [] ? '-' : implode('|', array_map(preg_quote(...), $sns))) . ')".*');
        $this->uebernimm();
        $this->SetStatus($this->sn() === '' ? 104 : 102);
    }

    private function sn(): string
    {
        return trim($this->ReadPropertyString('SN'));
    }

    private function ocean(): string
    {
        return trim($this->ReadPropertyString('PowerOcean'));
    }

    private function zwei(): bool
    {
        return str_starts_with($this->sn(), 'C37');
    }

    private function alleFelder(): array
    {
        $zwei = $this->zwei();
        $ampere = self::regler(6, str_starts_with($this->sn(), 'C371') ? 32 : 16, 1, 'A', 'gauge');
        $felder = [
            'Laden'          => ['b', 'Laden', 1, self::schalter('charging-station'), true],
            'Status'         => ['i', 'Status', 2, self::auswahl(self::STATUS, 'car-side-bolt')],
            'Leistung'       => ['f', 'Ladeleistung', 3, self::wert('W', 0, 'bolt')],
            'Modus'          => ['i', 'Lademodus', 4, self::auswahl($zwei ? [1 => 'Schnell', 2 => 'Solar', 3 => 'Eigener Strom', 4 => 'Smart'] : [1 => 'Schnell', 2 => 'Solar']), true],
            'SitzungEnergie' => ['f', 'Ladevorgang Energie', 5, self::wert('kWh', 2)],
            'SitzungDauer'   => ['i', 'Ladevorgang Dauer', 6, self::wert('min')],
            'SitzungSolar'   => ['f', 'Ladevorgang aus Solar', 7, self::wert('kWh', 2)],
            'SitzungNetz'    => ['f', 'Ladevorgang aus Netz', 8, self::wert('kWh', 2)],
            'SitzungAkku'    => ['f', 'Ladevorgang aus Akku', 9, self::wert('kWh', 2)],
            'Energie'        => ['f', 'Energie gesamt', 10, self::wert('kWh', 2)],
            'Maximalstrom'   => ['f', 'Maximalstrom', 11, $ampere, $zwei],
            'Ladestrom'      => ['f', 'Ladestrom Vorgabe', 12, self::wert('A', 1)],
            'SolarMinimum'   => ['f', 'Mindeststrom im Solarmodus', 13, $ampere, $zwei],
            'EigenerStrom'   => ['f', 'Eigener Strom', 14, $ampere, $zwei],
            'PhasenVorgabe'  => ['i', 'Phasen Vorgabe', 15, self::auswahl([0 => 'Automatisch', 1 => 'Einphasig', 2 => 'Dreiphasig']), $zwei],
            'Phasen'         => ['i', 'Phasen', 16, self::auswahl([0 => 'Dreiphasig', 1 => 'Einphasig'])],
            'Kabelsperre'    => ['b', 'Kabel verriegelt', 17, self::janein('ja', 'nein')],
            'AutoStart'      => ['b', 'Laden beim Einstecken', 18, self::schalter('plug'), true],
            'AkkuSperre'     => ['b', 'Hausakku nicht fürs Auto', 19, self::schalter('battery-slash'), true],
            'Dauerladen'     => ['b', 'Durchgehend laden', 20, self::schalter('infinity'), true],
            'Fahrzeug'       => ['s', 'Fahrzeug', 21, '']
        ];
        for ($i = 1; $i <= 3; $i++) {
            $felder['Spannung' . $i] = ['f', 'Spannung L' . $i, 30 + $i, self::wert('V', 1)];
            $felder['Strom' . $i] = ['f', 'Strom L' . $i, 33 + $i, self::wert('A', 2)];
        }
        return $felder;
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === 'Pruefen') {
            $this->pruefe($this->zwei() ? 60 : 20);
            return;
        }
        $ocean = $this->ocean();
        if (strlen($ocean) !== 16 || strlen($this->sn()) !== 16) {
            throw new Exception('Seriennummern von Ladestation und PowerOcean fehlen in den Einstellungen');
        }
        $this->sende($ocean, $this->zwei() ? $this->befehlZwei($Ident, $Value, $ocean) : $this->befehlEins($Ident, $Value, $ocean));
    }

    private function befehlEins(string $ident, mixed $wert, string $ocean): string
    {
        $wer = EcoProto::bytes(1, $this->sn());
        if ($ident === 'Laden') {
            return EcoProto::befehl(209, 100, $wer . EcoProto::zahl(2, $wert ? 2 : 1), $ocean, true);
        }
        [$feld, $zahl] = match ($ident) {
            'AutoStart'  => [4, $wert ? 1 : 0],
            'Modus'      => [5, $this->grenze($wert, 1, 2)],
            'AkkuSperre' => [6, $wert ? 1 : 0],
            'Dauerladen' => [7, $wert ? 1 : 0],
            default      => throw new Exception('Nicht schaltbar: ' . $ident)
        };
        return EcoProto::befehl(209, 99, $wer . EcoProto::float32(2, 0.0) . EcoProto::zahl($feld, $zahl), $ocean, true);
    }

    private function befehlZwei(string $ident, mixed $wert, string $ocean): string
    {
        $adresse = $this->ReadAttributeInteger('Adresse');
        if ($adresse === 0) {
            throw new Exception('Die Ladestation hat ihre Adresse noch nicht gemeldet');
        }
        $wer = EcoProto::bytes(1, EcoProto::zahl(1, $adresse) . EcoProto::bytes(2, $this->sn()));
        if ($ident === 'Laden') {
            return EcoProto::befehl(241, 100, $wer . EcoProto::zahl(2, $wert ? 2 : 1), '', false);
        }
        $max = str_starts_with($this->sn(), 'C371') ? 32 : 16;
        [$feld, $zahl] = match ($ident) {
            'Modus'         => [2, $this->grenze($wert, 1, 4)],
            'Maximalstrom'  => [3, 10 * $this->grenze($wert, 6, $max)],
            'SolarMinimum'  => [4, 10 * $this->grenze($wert, 6, $max)],
            'PhasenVorgabe' => [5, $this->grenze($wert, 0, 2)],
            'EigenerStrom'  => [6, 10 * $this->grenze($wert, 6, $max)],
            default         => throw new Exception('Nicht schaltbar: ' . $ident)
        };
        return EcoProto::befehl(241, 102, $wer . EcoProto::bytes(4, EcoProto::zahl($feld, $zahl)), $ocean, false);
    }

    public function ReceiveData(string $JSONString): string
    {
        $d = json_decode($JSONString, true);
        $pdata = hex2bin($d['Pdata'] ?? '');
        if ($this->sn() === '' || $pdata === false) {
            return '';
        }
        $art = $d['Func'] . '/' . $d['Cmd'];
        if ($d['Weg'] === 'set') {
            $ergebnis = EcoProto::werte($pdata)[2] ?? 0;
            if (in_array($art, ['209/99', '209/100'], true) && is_int($ergebnis) && $ergebnis !== 0) {
                $this->LogMessage('Ladestation: Befehl ' . $art . ' beantwortet mit ' . $ergebnis, KL_WARNING);
            }
            return '';
        }
        if ($d['Src'] === 32) {
            return '';
        }
        if ($d['SN'] === $this->sn()) {
            $gefunden = match ($art) {
                '2/33'   => $this->herzschlag($pdata),
                '2/34'   => $this->parameter(EcoProto::werte($pdata)),
                '241/44' => $this->einstellungen($pdata),
                default  => false
            };
        } elseif ($d['SN'] === $this->ocean()) {
            $gefunden = match ($art) {
                '209/8'  => $this->eins(EcoProto::werte($pdata)),
                '241/3'  => $this->ueberOcean($pdata),
                '241/33' => $this->ueberOceanLeistung($pdata),
                default  => $d['Func'] === 209 && str_contains($pdata, $this->sn()) // nur ein Lebenszeichen
            };
        } else {
            return '';
        }
        if ($gefunden && $d['Weg'] === 'push') {
            $this->gehoert();
        }
        return '';
    }

    private function zustand(mixed $status): void
    {
        if (!isset(self::STATUS[$status ?? -1])) {
            return;
        }
        $this->setze('Status', $status);
        $this->setze('Laden', $status === 3);
    }

    // ---- PowerPulse 1 ----

    private function eins(array $f): bool
    {
        if (($f[1] ?? '') !== $this->sn()) {
            return false;
        }
        $this->zustand($f[6] ?? null);
        if (isset($f[8])) {
            $this->setze('Leistung', round((float) $f[8]) + 0.0);
        }
        if (isset($f[9]) && is_float($f[9])) {
            $this->zaehleSitzung($f[9] / 1000);
            $this->setze('SitzungEnergie', round($f[9] / 1000, 3));
        }
        $this->setze('Modus', in_array($f[10] ?? 0, [1, 2], true) ? $f[10] : null);
        $this->setze('SitzungDauer', isset($f[11]) ? intdiv((int) $f[11], 60) : null);
        if (is_string($f[14] ?? null)) {
            $this->setze('Fahrzeug', $f[14] === '-1' ? '' : $f[14]);
        }
        $this->setze('AutoStart', $f[5] ?? null);
        $this->setze('AkkuSperre', $f[17] ?? null);
        $this->setze('Dauerladen', isset($f[18]) ? ($f[18] & 1) === 1 : null);
        return true;
    }

    /** PowerPulse 1 kennt keinen Gesamtzähler: den Zuwachs des laufenden Ladevorgangs aufsummieren. */
    private function zaehleSitzung(float $kwh): void
    {
        if (!$this->gibtEs('SitzungEnergie')) {
            $this->setze('Energie', round($kwh, 3));
            return;
        }
        $alt = $this->GetValue('SitzungEnergie');
        $zuwachs = $kwh >= $alt ? $kwh - $alt : $kwh;
        if ($zuwachs > 0.0005) {
            $this->setze('Energie', round(($this->gibtEs('Energie') ? $this->GetValue('Energie') : 0.0) + $zuwachs, 3));
        }
    }

    // ---- PowerPulse 2, eigene Meldungen ----

    private function herzschlag(string $pdata): bool
    {
        $f = EcoProto::werte($pdata);
        $this->zustand($f[1] ?? null);
        $modus = is_string($f[63] ?? null) ? EcoProto::werte($f[63])[4] ?? null : null;
        $allein = [1 => 1, 2 => 3, 3 => 2, 5 => 4][$f[16] ?? 0] ?? null; // ohne PowerOcean andere Nummern
        $modus = $allein ?? $modus;
        $this->setze('Modus', in_array($modus, [1, 2, 3, 4], true) ? $modus : null);
        $this->setze('Ladestrom', isset($f[17]) ? $f[17] / 10 : null);
        $this->setze('Maximalstrom', isset($f[18]) ? $f[18] / 10 : null);
        $this->setze('Phasen', in_array($f[21] ?? -1, [0, 1], true) ? $f[21] : null);
        if (($f[44] ?? 0) > 0) {
            $this->setze('Energie', $f[44] / 1000);
        }
        if (($f[1] ?? 1) !== 1) { // im Leerlauf stehen hier noch die Werte des letzten Ladevorgangs
            $this->setze('SitzungDauer', isset($f[41]) ? intdiv($f[41], 60) : null);
            foreach (['SitzungEnergie' => 42, 'SitzungSolar' => 45, 'SitzungNetz' => 46, 'SitzungAkku' => 47] as $ident => $nr) {
                $this->setze($ident, isset($f[$nr]) ? $f[$nr] / 1000 : null);
            }
        }
        if (is_string($f[8] ?? null)) {
            $l = EcoProto::werte($f[8]);
            $this->setze('Leistung', isset($l[4]) ? round($l[4]) + 0.0 : null);
            for ($i = 1; $i <= 3; $i++) {
                $this->setze('Spannung' . $i, isset($l[6 + $i]) ? round($l[6 + $i], 1) + 0.0 : null);
                $this->setze('Strom' . $i, isset($l[9 + $i]) ? round($l[9 + $i], 2) + 0.0 : null);
            }
        }
        return $f !== [];
    }

    private function parameter(array $f): bool
    {
        $this->setze('Maximalstrom', isset($f[9]) ? $f[9] / 10 : null);
        $this->setze('Kabelsperre', $f[19] ?? null);
        return $f !== [];
    }

    private function einstellungen(string $pdata): bool
    {
        foreach (EcoProto::unter($pdata, 1) as $koerper) {
            $f = EcoProto::werte($koerper);
            $this->merkeAdresse($f[1] ?? null);
            $block = is_string($f[4] ?? null) ? EcoProto::werte($f[4])[8] ?? null : null;
            if (is_string($block)) {
                $b = EcoProto::werte($block);
                $this->vorgaben($b[6] ?? null, $b[7] ?? null, $b[8] ?? null);
            }
        }
        return true;
    }

    private function vorgaben(?int $minimum, ?int $phasen, ?int $eigener): void
    {
        $this->setze('SolarMinimum', $minimum === null ? null : $minimum / 10);
        $this->setze('PhasenVorgabe', in_array($phasen, [0, 1, 2], true) ? $phasen : null);
        $this->setze('EigenerStrom', $eigener === null ? null : $eigener / 10);
    }

    /** true, wenn die Meldung diese Ladestation meint. */
    private function merkeAdresse(mixed $wer): bool
    {
        $w = is_string($wer) ? EcoProto::werte($wer) : [];
        if (($w[2] ?? '') !== $this->sn()) {
            return false;
        }
        if (is_int($w[1] ?? null) && $w[1] > 0 && $w[1] !== $this->ReadAttributeInteger('Adresse')) {
            $this->WriteAttributeInteger('Adresse', $w[1]);
        }
        return true;
    }

    // ---- PowerPulse 2 über den PowerOcean ----

    private function ueberOcean(string $pdata): bool
    {
        $f = EcoProto::werte($pdata);
        if (!$this->merkeAdresse($f[1] ?? null) || !is_string($f[4] ?? null)) {
            return false;
        }
        $p = EcoProto::werte($f[4]);
        $this->zustand($p[4] ?? null);
        $this->setze('Leistung', is_int($p[6] ?? null) ? $p[6] : null);
        if (is_string($p[1] ?? null)) {
            $s = EcoProto::werte($p[1]);
            $this->setze('Modus', in_array($s[2] ?? 0, [1, 2, 3, 4], true) ? $s[2] : null);
            $this->setze('Maximalstrom', isset($s[3]) ? $s[3] / 10 : null);
            $this->vorgaben($s[4] ?? null, $s[5] ?? null, $s[6] ?? null);
        }
        return true;
    }

    private function ueberOceanLeistung(string $pdata): bool
    {
        foreach (EcoProto::unter($pdata, 1) as $eintrag) {
            $f = EcoProto::werte($eintrag);
            if ($this->merkeAdresse($f[1] ?? null)) {
                if (is_float($f[2] ?? null) && $f[2] >= 0 && $f[2] < 100000) {
                    $this->setze('Leistung', round($f[2]) + 0.0);
                }
                return true;
            }
        }
        return false;
    }
}
