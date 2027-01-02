<?php

declare(strict_types=1);

require_once __DIR__ . '/EcoProto.php';

/**
 * Gemeinsames der drei Gerätemodule. Jedes Modul beschreibt seine Variablen in felder():
 * Ident => [Typ, Name, Position, Darstellung, schaltbar]. Angelegt wird eine Variable erst mit
 * ihrem ersten Wert, so steht nie eine Null da, die niemand gemessen hat.
 */
trait EcoGeraet
{
    private static string $D_SCHALTER = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';
    private static string $D_REGLER = '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}';
    private static string $D_WERT = '{3319437D-7CDE-699D-750A-3C6A3841FA75}';
    private static string $D_AUFZAEHLUNG = '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}';

    private function erstelle(): void
    {
        $this->RegisterTimer('Pruefen', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Pruefen\', 0);');
        $this->RegisterVariableBoolean('Erreichbar', 'Erreichbar', self::janein('ja', 'nein'), 0);
    }

    private function uebernimm(): void
    {
        foreach ($this->alleFelder() as $ident => $feld) {
            if ($this->gibtEs((string) $ident)) {
                $this->lege((string) $ident, $feld);
            }
        }
        $this->SetTimerInterval('Pruefen', 60000);
    }

    // ---- Darstellungen ----

    private static function wert(string $einheit, int $stellen = 0, string $symbol = ''): array
    {
        return ['PRESENTATION' => self::$D_WERT, 'DIGITS' => $stellen, 'SUFFIX' => $einheit === '' ? '' : ' ' . $einheit, 'ICON' => $symbol];
    }

    private static function regler(float $min, float $max, float $schritt, string $einheit, string $symbol = ''): array
    {
        return ['PRESENTATION' => self::$D_REGLER, 'MIN' => $min, 'MAX' => $max, 'STEP_SIZE' => $schritt, 'SUFFIX' => ' ' . $einheit, 'ICON' => $symbol];
    }

    private static function schalter(string $symbol): array
    {
        return ['PRESENTATION' => self::$D_SCHALTER, 'ICON_TRUE' => $symbol, 'ICON_FALSE' => $symbol, 'USE_ICON_FALSE' => false, 'USAGE_TYPE' => 0];
    }

    private static function auswahl(array $werte, string $symbol = ''): array
    {
        $optionen = [];
        foreach ($werte as $wert => $text) {
            $optionen[] = ['Value' => $wert, 'Caption' => $text, 'IconActive' => false, 'IconValue' => ''];
        }
        return ['PRESENTATION' => self::$D_AUFZAEHLUNG, 'ICON' => $symbol, 'OPTIONS' => json_encode($optionen)];
    }

    private static function janein(string $ja, string $nein): array
    {
        return ['PRESENTATION' => self::$D_AUFZAEHLUNG, 'ICON' => '', 'OPTIONS' => json_encode([
            ['Value' => false, 'Caption' => $nein, 'IconActive' => false, 'IconValue' => ''],
            ['Value' => true, 'Caption' => $ja, 'IconActive' => false, 'IconValue' => '']
        ])];
    }

    // ---- Variablen ----

    private function gibtEs(string $ident): bool
    {
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false;
    }

    private function lege(string $ident, array $feld): void
    {
        [$typ, $name, $pos, $darstellung] = $feld;
        if ($typ === 'i' && isset($darstellung['MAX'])) { // Symcon verlangt den Typ der Variable
            foreach (['MIN', 'MAX', 'STEP_SIZE'] as $grenze) {
                $darstellung[$grenze] = (int) $darstellung[$grenze];
            }
        }
        match ($typ) {
            'b' => $this->RegisterVariableBoolean($ident, $name, $darstellung, $pos),
            'i' => $this->RegisterVariableInteger($ident, $name, $darstellung, $pos),
            'f' => $this->RegisterVariableFloat($ident, $name, $darstellung, $pos),
            's' => $this->RegisterVariableString($ident, $name, $darstellung, $pos)
        };
        if ($feld[4] ?? false) {
            $this->EnableAction($ident);
        }
    }

    private function setze(string $ident, mixed $wert): void
    {
        $feld = $this->alleFelder()[$ident] ?? null;
        if ($feld === null || $wert === null || (is_float($wert) && !is_finite($wert))) {
            return;
        }
        $wert = match ($feld[0]) {
            'b' => (bool) $wert,
            'i' => (int) $wert,
            'f' => (float) $wert,
            's' => (string) $wert
        };
        if (!$this->gibtEs($ident)) {
            $this->lege($ident, $feld);
            $this->SetValue($ident, $wert);
        } elseif ($this->GetValue($ident) !== $wert) {
            $this->SetValue($ident, $wert);
        }
    }

    /** Prozentwerte außerhalb 0–100 sind Platzhalter der Anlage, keine Messung. */
    private function prozent(string $ident, mixed $wert): void
    {
        if (is_numeric($wert) && $wert >= 0 && $wert <= 100) {
            $this->setze($ident, $wert);
        }
    }

    // ---- Energie aus Leistung ----

    /**
     * Zählt Leistung (W) zu Energie (kWh) auf: Der letzte Wert gilt bis zum neuen. Lücken über
     * $luecke Sekunden zählen nicht. Geschrieben wird höchstens einmal pro Minute.
     */
    private function zaehle(array $leistungen, int $luecke): void
    {
        $schloss = 'ECOGERAET_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($schloss, 1000)) {
            return;
        }
        $stand = json_decode($this->GetBuffer('Zaehler'), true) ?: [];
        $jetzt = $this->zeit();
        $schreibe = [];
        foreach ($leistungen as $ident => $watt) {
            $z = $stand[$ident] ?? null;
            if ($z === null) {
                $z = ['kwh' => $this->gibtEs($ident) ? $this->GetValue($ident) : 0.0, 'w' => $watt, 't' => $jetzt, 'geschrieben' => 0.0];
            } else {
                $dauer = $jetzt - $z['t'];
                if ($dauer > 0 && $dauer <= $luecke) {
                    $z['kwh'] += max(0.0, (float) $z['w']) * $dauer / 3600000;
                }
                $z['w'] = $watt;
                $z['t'] = $jetzt;
            }
            if ($jetzt - $z['geschrieben'] >= 60) {
                $z['geschrieben'] = $jetzt;
                $schreibe[$ident] = round($z['kwh'], 4);
            }
            $stand[$ident] = $z;
        }
        $this->SetBuffer('Zaehler', json_encode($stand));
        IPS_SemaphoreLeave($schloss);
        foreach ($schreibe as $ident => $kwh) {
            $this->setze($ident, $kwh);
        }
    }

    protected function zeit(): float
    {
        return microtime(true);
    }

    // ---- Erreichbarkeit ----

    private function gehoert(): void
    {
        $this->SetBuffer('Zuletzt', (string) time());
        if (!$this->GetValue('Erreichbar')) {
            $this->SetValue('Erreichbar', true);
        }
    }

    private function pruefe(int $minuten): void
    {
        if ($this->GetValue('Erreichbar') && time() - (int) $this->GetBuffer('Zuletzt') > $minuten * 60) {
            $this->SetValue('Erreichbar', false);
        }
    }

    // ---- Befehle ----

    /** Schickt einen Befehl über das Konto. Der neue Zustand kommt erst mit der Rückmeldung. */
    private function sende(string $sn, string $befehl): void
    {
        if (!$this->HasActiveParent()) {
            throw new Exception('EcoFlow Konto ist nicht aktiv');
        }
        $antwort = $this->SendDataToParent(json_encode([
            'DataID'  => '{8C479ED8-F522-4935-AE50-005AA26ECD19}',
            'SN'      => $sn,
            'Payload' => bin2hex($befehl)
        ]));
        if ($antwort !== 'ok') {
            throw new Exception('EcoFlow: ' . ($antwort === '' ? 'keine Antwort vom Konto' : $antwort));
        }
    }

    private function grenze(mixed $wert, int $min, int $max): int
    {
        $wert = (int) round((float) $wert);
        if ($wert < $min || $wert > $max) {
            throw new Exception('Wert ' . $wert . ' liegt nicht zwischen ' . $min . ' und ' . $max);
        }
        return $wert;
    }
}
