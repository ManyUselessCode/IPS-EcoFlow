<?php

declare(strict_types=1);

/**
 * Protobuf lesen und schreiben, so weit EcoFlow es braucht. Feldnummern nach den Projekten
 * shuette42/ecoflow-energy-ha und mpollmeier/ecoflow-powerocean-plus-client (beide MIT).
 */
final class EcoProto
{
    // ---- Schreiben ----

    public static function varint(int $wert): string
    {
        $aus = '';
        do {
            $byte = $wert & 0x7F;
            $wert = ($wert >> 7) & 0x01FFFFFFFFFFFFFF; // ohne Vorzeichen schieben
            $aus .= chr($wert !== 0 ? $byte | 0x80 : $byte);
        } while ($wert !== 0);
        return $aus;
    }

    public static function zahl(int $feld, int $wert): string
    {
        return self::varint($feld << 3) . self::varint($wert);
    }

    public static function bytes(int $feld, string $wert): string
    {
        return self::varint($feld << 3 | 2) . self::varint(strlen($wert)) . $wert;
    }

    public static function float32(int $feld, float $wert): string
    {
        return self::varint($feld << 3 | 5) . pack('g', $wert);
    }

    // ---- Lesen ----

    /** Alle Felder als Liste [Feld, Typ, Wert]; Float32 schon umgerechnet. null bei kaputten Daten. */
    public static function felder(string $daten): ?array
    {
        $liste = [];
        $pos = 0;
        $ende = strlen($daten);
        while ($pos < $ende) {
            $kopf = self::liesVarint($daten, $pos);
            if ($kopf === null || ($kopf >> 3) < 1) {
                return null;
            }
            $typ = $kopf & 7;
            switch ($typ) {
                case 0:
                    $wert = self::liesVarint($daten, $pos);
                    if ($wert === null) {
                        return null;
                    }
                    break;
                case 1:
                case 5:
                    $laenge = $typ === 1 ? 8 : 4;
                    if ($pos + $laenge > $ende) {
                        return null;
                    }
                    $wert = unpack($typ === 1 ? 'e' : 'g', substr($daten, $pos, $laenge))[1];
                    $pos += $laenge;
                    break;
                case 2:
                    $laenge = self::liesVarint($daten, $pos);
                    if ($laenge === null || $laenge < 0 || $laenge > $ende - $pos) {
                        return null;
                    }
                    $wert = substr($daten, $pos, $laenge);
                    $pos += $laenge;
                    break;
                default:
                    return null;
            }
            $liste[] = [$kopf >> 3, $typ, $wert];
        }
        return $liste;
    }

    /** Felder als Feld => Wert, bei Wiederholung gilt das letzte. */
    public static function werte(string $daten): array
    {
        $werte = [];
        foreach (self::felder($daten) ?? [] as [$feld, , $wert]) {
            $werte[$feld] = $wert;
        }
        return $werte;
    }

    /** Alle Untermeldungen eines wiederholten Feldes. */
    public static function unter(string $daten, int $gesucht): array
    {
        $treffer = [];
        foreach (self::felder($daten) ?? [] as [$feld, $typ, $wert]) {
            if ($feld === $gesucht && $typ === 2) {
                $treffer[] = $wert;
            }
        }
        return $treffer;
    }

    private static function liesVarint(string $daten, int &$pos): ?int
    {
        $wert = 0;
        for ($schub = 0; $schub < 70; $schub += 7) {
            if ($pos >= strlen($daten)) {
                return null;
            }
            $byte = ord($daten[$pos++]);
            $wert |= ($byte & 0x7F) << $schub;
            if ($byte < 0x80) {
                return $wert;
            }
        }
        return null;
    }

    // ---- Umschlag (Send_Header_Msg) ----

    /** Zerlegt eine MQTT-Nachricht in ihre Meldungen und macht die XOR-Verschleierung rückgängig. */
    public static function meldungen(string $nachricht): array
    {
        $aus = [];
        foreach (self::unter($nachricht, 1) as $kopf) {
            $f = self::werte($kopf);
            $pdata = is_string($f[1] ?? null) ? $f[1] : '';
            if (($f[6] ?? 0) === 1 && $pdata !== '') {
                $klar = $pdata ^ str_repeat(chr(($f[14] ?? 0) & 0xFF), strlen($pdata));
                if (self::felder($klar) !== null) {
                    $pdata = $klar;
                }
            }
            $aus[] = [
                'src'   => $f[2] ?? 0,
                'func'  => $f[8] ?? 0,
                'cmd'   => $f[9] ?? 0,
                'code'  => is_string($f[22] ?? null) ? $f[22] : '',
                'pdata' => $pdata
            ];
        }
        return $aus;
    }

    public static function seq(): int
    {
        return (int) (microtime(true) * 1000) & 0x7FFFFFFF;
    }

    /** Alle Werte vom Gerät abfragen. */
    public static function abfrage(): string
    {
        return self::bytes(1, self::zahl(2, 32) . self::zahl(3, 32) . self::zahl(14, self::seq()) . self::bytes(23, 'Android'));
    }

    /**
     * Befehl an den PowerOcean. $neu: Umschlag der Android-App (ohne Prüftyp, mit Produkt 1, Version 19),
     * sonst der für Ladegrenzen und PowerPulse 2 aufgezeichnete.
     */
    public static function befehl(int $func, int $cmd, string $pdata, string $sn, bool $neu): string
    {
        $kopf = ($pdata !== '' ? self::bytes(1, $pdata) : '')
            . self::zahl(2, 32) . self::zahl(3, 96) . self::zahl(4, 1) . self::zahl(5, 1)
            . ($neu ? '' : self::zahl(7, 3))
            . self::zahl(8, $func) . self::zahl(9, $cmd) . self::zahl(10, strlen($pdata)) . self::zahl(11, 1)
            . self::zahl(14, self::seq())
            . ($neu ? self::zahl(15, 1) : '')
            . self::zahl(16, $neu ? 19 : 3) . self::zahl(17, 1)
            . self::bytes(23, $neu ? 'android' : 'ios')
            . ($sn !== '' ? self::bytes(25, $sn) : '');
        return self::bytes(1, $kopf);
    }

    /** Befehl an eine Steckdose. */
    public static function befehlSteckdose(int $cmd, int $wert, string $sn): string
    {
        $pdata = self::zahl(1, $wert);
        return self::bytes(1, self::bytes(1, $pdata) . self::zahl(2, 32) . self::zahl(3, 53) . self::zahl(8, 2)
            . self::zahl(9, $cmd) . self::zahl(10, strlen($pdata)) . self::zahl(11, 1)
            . self::zahl(14, self::seq()) . self::bytes(25, $sn));
    }

    /** Hält den Datenstrom des PowerOcean offen (stellt an der Anlage nichts um). */
    public static function strom(string $sn): string
    {
        return self::befehl(96, 97, self::zahl(1, 1), $sn, true);
    }
}
