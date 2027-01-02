# IPS-EcoFlow

Symcon-Module für EcoFlow PowerOcean Plus, PowerPulse (Ladestation) und Smart Plug (Steckdose). EcoFlow bietet für diese Geräte keine nutzbare offizielle Schnittstelle, deshalb meldet sich das Modul wie die Handy-App an und liest die Daten über MQTT (TLS) mit.

| Modul | Präfix | Aufgabe |
|---|---|---|
| EcoFlow Konto | `ECOKONTO` | Anmeldung, Verbindung, Geräteliste, Sperre „Schalten erlauben“ |
| EcoFlow PowerOcean | `ECOOCEAN` | PV, Netz, Hausverbrauch, Akkus, Betriebsart |
| EcoFlow Ladestation | `ECOLADE` | PowerPulse 1 (über den PowerOcean) und PowerPulse 2 |
| EcoFlow Steckdose | `ECODOSE` | Smart Plug |

Braucht Symcon 9.1. Das Konto sitzt auf einem eigenen Client Socket, den es selbst einstellt. Die Geräte hängen am Konto und brauchen nur ihre Seriennummer, sie steht in der Liste im Konto.

- Eine Variable entsteht erst mit ihrem ersten Wert.
- Der PowerOcean hat eine eigene, animierte Kachel: Haus mit Stromfluss, Ladestand und die Energien von heute aus dem Archiv. Dafür müssen die vier Energien als Zähler aufgezeichnet werden. In der Visualisierung „Instanzspezifische Darstellung“ wählen. Foto: [Tyrone Sanders, Unsplash](https://unsplash.com/photos/kEjrQ8h9Bgc).
- Ein geschalteter Wert ändert sich erst, wenn das Gerät ihn zurückmeldet.
- Ohne „Schalten erlauben“ sendet das Konto nur Abfragen und hält den Datenstrom offen, umgestellt wird nichts.
- Nach drei abgelehnten Anmeldungen ist Schluss bis zum nächsten „Übernehmen“.

`ECOKONTO_Geraete(ID)` liefert die Geräte, `ECOKONTO_Pakete(ID)` die letzten Meldungen zur Fehlersuche.

Die Schnittstelle ist inoffiziell und kann sich jederzeit ändern. Das Protokoll stammt aus [shuette42/ecoflow-energy-ha](https://github.com/shuette42/ecoflow-energy-ha) und [mpollmeier/ecoflow-powerocean-plus-client](https://github.com/mpollmeier/ecoflow-powerocean-plus-client), beide MIT.

Tests: `php tests/test.php`
