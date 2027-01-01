<?php

declare(strict_types=1);

/** Die wenigen MQTT-3.1.1-Pakete, die das Konto braucht. Gesendet wird mit QoS 0. */
final class EcoMqtt
{
    public const CONNACK = 2;
    public const PUBLISH = 3;
    public const SUBACK = 9;
    public const PINGRESP = 13;

    private const MAX_PAKET = 1048576;

    public static function connect(string $client, string $benutzer, string $passwort, int $keepalive): string
    {
        return self::paket(0x10, self::text('MQTT') . "\x04\xC2" . pack('n', $keepalive)
            . self::text($client) . self::text($benutzer) . self::text($passwort));
    }

    public static function subscribe(int $id, array $themen): string
    {
        $inhalt = pack('n', $id);
        foreach ($themen as $thema) {
            $inhalt .= self::text($thema) . "\x00";
        }
        return self::paket(0x82, $inhalt);
    }

    public static function publish(string $thema, string $daten): string
    {
        return self::paket(0x30, self::text($thema) . $daten);
    }

    public static function puback(int $id): string
    {
        return self::paket(0x40, pack('n', $id));
    }

    public static function ping(): string
    {
        return "\xC0\x00";
    }

    public static function trennen(): string
    {
        return "\xE0\x00";
    }

    /**
     * Nimmt vollständige Pakete vorn aus dem Puffer. null, wenn der Datenstrom unbrauchbar ist.
     * @return array<int, array{typ:int, flags:int, inhalt:string}>|null
     */
    public static function pakete(string &$puffer): ?array
    {
        $pakete = [];
        while (strlen($puffer) >= 2) {
            $laenge = 0;
            $pos = 1;
            $fertig = false;
            for ($i = 0; $i < 4; $i++) {
                if ($pos >= strlen($puffer)) {
                    return $pakete;
                }
                $byte = ord($puffer[$pos++]);
                $laenge |= ($byte & 0x7F) << (7 * $i);
                if ($byte < 0x80) {
                    $fertig = true;
                    break;
                }
            }
            if (!$fertig || $laenge > self::MAX_PAKET) {
                return null;
            }
            if (strlen($puffer) < $pos + $laenge) {
                return $pakete;
            }
            $pakete[] = ['typ' => ord($puffer[0]) >> 4, 'flags' => ord($puffer[0]) & 15, 'inhalt' => substr($puffer, $pos, $laenge)];
            $puffer = substr($puffer, $pos + $laenge);
        }
        return $pakete;
    }

    /** @return array{thema:string, daten:string, id:int}|null  id 0 = keine Bestätigung nötig */
    public static function nachricht(array $paket): ?array
    {
        $inhalt = $paket['inhalt'];
        if (strlen($inhalt) < 2) {
            return null;
        }
        $n = unpack('n', $inhalt)[1];
        $pos = 2 + $n;
        $qos = ($paket['flags'] >> 1) & 3;
        if (strlen($inhalt) < $pos + ($qos > 0 ? 2 : 0)) {
            return null;
        }
        $id = 0;
        if ($qos > 0) {
            $id = unpack('n', substr($inhalt, $pos, 2))[1];
            $pos += 2;
        }
        return ['thema' => substr($inhalt, 2, $n), 'daten' => substr($inhalt, $pos), 'id' => $id];
    }

    private static function text(string $text): string
    {
        return pack('n', strlen($text)) . $text;
    }

    private static function paket(int $kopf, string $inhalt): string
    {
        $laenge = strlen($inhalt);
        $bytes = '';
        do {
            $byte = $laenge & 0x7F;
            $laenge >>= 7;
            $bytes .= chr($laenge > 0 ? $byte | 0x80 : $byte);
        } while ($laenge > 0);
        return chr($kopf) . $bytes . $inhalt;
    }
}
