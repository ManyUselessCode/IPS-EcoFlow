<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EcoGeraet.php';

/** EcoFlow Steckdose (Smart Plug, Seriennummer HW52…). Die Energie zählt das Modul aus der Leistung auf. */
class EcoFlowSteckdose extends IPSModuleStrict
{
    use EcoGeraet;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('SN', '');
        $this->erstelle();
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
        return [
            'Schalter'   => ['b', 'Schalter', 1, self::schalter('plug'), true],
            'Leistung'   => ['f', 'Leistung', 2, self::wert('W', 1, 'bolt')],
            'Energie'    => ['f', 'Energie', 3, self::wert('kWh', 2)],
            'Spannung'   => ['f', 'Spannung', 4, self::wert('V')],
            'Strom'      => ['f', 'Strom', 5, self::wert('A', 2)],
            'Frequenz'   => ['f', 'Frequenz', 6, self::wert('Hz')],
            'Temperatur' => ['f', 'Temperatur', 7, self::wert('°C', 0, 'thermometer')],
            'LED'        => ['i', 'LED-Helligkeit', 8, self::regler(0, 100, 1, '%', 'lightbulb'), true],
            'Grenze'     => ['i', 'Leistungsgrenze', 9, self::regler(0, 2500, 50, 'W', 'gauge'), true],
            'Fehler'     => ['i', 'Fehlercode', 10, self::wert('')],
            'Warnung'    => ['i', 'Warncode', 11, self::wert('')]
        ];
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        $sn = trim($this->ReadPropertyString('SN'));
        match ($Ident) {
            'Pruefen'  => $this->pruefe(10),
            'Schalter' => $this->sende($sn, EcoProto::befehlSteckdose(129, $Value ? 1 : 0, $sn)),
            'LED'      => $this->sende($sn, EcoProto::befehlSteckdose(130, (int) round($this->grenze($Value, 0, 100) * 1023 / 100), $sn)),
            'Grenze'   => $this->sende($sn, EcoProto::befehlSteckdose(137, $this->grenze($Value, 0, 2500), $sn)),
            default    => throw new Exception('Nicht schaltbar: ' . $Ident)
        };
    }

    public function ReceiveData(string $JSONString): string
    {
        $d = json_decode($JSONString, true);
        $pdata = hex2bin($d['Pdata'] ?? '');
        if ($d['SN'] !== trim($this->ReadPropertyString('SN')) || $pdata === false || $d['Weg'] === 'set' || $d['Src'] === 32) {
            return '';
        }
        if ($d['Weg'] === 'push') {
            $this->gehoert();
        }
        if ($d['Func'] !== 2 || $d['Cmd'] !== 1) {
            return '';
        }
        $f = EcoProto::werte($pdata); // was fehlt, hat sich nicht geändert
        $zahl = fn (int $nr): ?int => is_int($f[$nr] ?? null) ? $f[$nr] : null;
        $teil = fn (int $nr, float $teiler, int $stellen): ?float => $zahl($nr) === null ? null : round($zahl($nr) / $teiler, $stellen);

        $this->setze('Schalter', $zahl(11));
        $watt = $zahl(11) === 0 ? 0.0 : $teil(10, 10, 1);
        $this->setze('Leistung', $watt);
        $this->setze('Spannung', $zahl(9) === 0 ? null : $teil(9, 1, 0)); // kurze Nullen sind keine Messung
        $this->setze('Strom', $watt === 0.0 ? 0.0 : $teil(8, 1000, 2)); // der Strom kommt selten und bleibt sonst stehen
        $this->setze('Frequenz', $teil(7, 1, 0));
        $this->setze('Temperatur', $teil(6, 1, 0));
        $this->setze('LED', $zahl(12) === null ? null : min(100, (int) round($zahl(12) * 100 / 1023)));
        $this->setze('Grenze', $zahl(13));
        $this->setze('Fehler', $zahl(1));
        $this->setze('Warnung', $zahl(2) === 65535 ? 0 : $zahl(2));
        if ($this->gibtEs('Leistung')) {
            $this->zaehle(['Energie' => $this->GetValue('Leistung')], 600);
        }
        return '';
    }
}
