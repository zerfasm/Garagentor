# Garagentor-Modul für IP-Symcon

Steuert ein Garagentor über einen HomeMatic-Schaltaktor (Impuls auf den Schalteingang des Antriebs), führt den Torzustand nach, öffnet bei Anrufen freigegebener Rufnummern über den FRITZ!Box-Anrufmonitor und fährt eine Lüftungsposition über die Laufzeit an.

Getestet für: IP-Symcon 9, RaspberryMatic, HM-LC-Sw1-Pl-CT-R1, HomeMatic-Fensterkontakt, HM-PB-6-WM55. Mindestens IP-Symcon 7.0.

## Installation

**Variante A, Ordner kopieren:** Den Ordner `SymconGarage` in das Modulverzeichnis von Symcon kopieren (Linux/Raspberry Pi: `/var/lib/symcon/modules/`, Windows: `C:\ProgramData\Symcon\modules\`) und den Symcon-Dienst neu starten.

**Variante B, Git:** Den Ordner in ein Git-Repository legen und in der Konsole unter *Kern-Instanzen > Modules* (Modulverwaltung) mit der Repository-URL hinzufügen.

Danach: *Objekt hinzufügen > Instanz > Garagentor*. Symcon legt dabei automatisch einen *Client Socket* als übergeordnete Instanz an. Er wird für den Anrufmonitor benutzt.

## Einrichtung

1. **Anrufmonitor der FRITZ!Box einschalten:** An einem Telefon der FRITZ!Box `#96*5*` wählen. Danach lauscht die Box auf Port 1012.
2. **Geräte:** Den Schaltaktor-Kanal (HomeMatic-Instanz mit `STATE`) und die `STATE`-Variable des Fensterkontakts wählen. Standard: `false` = Tor zu. Falls es bei dir umgekehrt ist: *Sensor invertieren*.
3. **Anruf:** IP-Adresse der FRITZ!Box eintragen. Dann die Garagen-Rufnummer eintragen und die freigegebenen Rufnummern in die Liste aufnehmen. Format egal: `+49 171 …`, `0049171…` und `0171…` gelten als gleich.
4. **Taster:** Für jede Taste des HM-PB-6-WM55 die Variable `PRESS_SHORT` oder `PRESS_LONG` des Kanals wählen und eine Aktion zuordnen. Vorschlag: Taste 1 Öffnen, Taste 2 Schließen, Taste 3 Lüftung, jeweils `PRESS_LONG` = Stopp.
5. **Laufzeiten einlernen** (unten im Formular):
   - Tor ganz öffnen, dann *Laufzeit Zu einlernen*. Das Modul schließt das Tor und misst die Zeit, bis der Sensor „zu“ meldet.
   - Tor schließen, dann *Laufzeit Auf messen*. Sobald das Tor ganz offen steht, *Endlage offen erreicht* klicken.
6. **Lüftung:** *Fahrzeit bis Lüftungsposition* einstellen (z. B. 3000 ms) und mit dem Button *Lüftung* testen. Die Zeit muss so lang sein, dass der Fensterkontakt sicher „nicht zu“ meldet.
7. **Benachrichtigung:** Die gewünschten Kanäle einschalten (Symcon-App über die Kachel-Visualisierung, Telegram, Pushover) und unter *Ereignisse* festlegen, wofür eine Nachricht kommen soll.

## Wie das Modul den Torzustand kennt

Der Aktor gibt nur Impulse, deshalb führt das Modul einen Zustandsautomaten: Geschlossen, Öffnet, Offen, Schließt, Gestoppt, Lüftung, Unbekannt, Störung. Es merkt sich die letzte Fahrtrichtung und berechnet daraus, wie viele Impulse ein Befehl braucht (Impulsfolge Auf-Stopp-Zu-Stopp). Der Fensterkontakt setzt den Zustand bei „zu“ immer sicher auf *Geschlossen*.

| Befehl | Aus Zustand | Impulse |
| --- | --- | --- |
| Öffnen | Geschlossen | 1 |
| Öffnen | Lüftung / Gestoppt nach Auf | 3 (Zu, Stopp, Auf) |
| Schließen | Offen / Lüftung | 1 |
| Schließen | Öffnet | 2 (Stopp, Zu) |
| Lüftung | Geschlossen | 2 (Auf, nach X s Stopp) |
| Lüftung | sonst | erst Schließen, dann Lüftung |
| Schließen | Unbekannt / Störung | Referenzfahrt: bis zu 4 Impulse, bis der Sensor „zu“ meldet |

Wird das Tor per Handsender oder Wandtaster bewegt, erkennt das Modul das am Sensor (Öffnen aus „zu“ und Schließen bis „zu“). Bewegungen, die den Sensor nicht berühren, kann es nicht sehen. Dann den Status unten im Formular korrigieren oder das Tor einmal schließen.

## Sicherheit

- Nur Anrufe auf die Garagen-Rufnummer zählen. Unterdrückte und unbekannte Nummern werden nie akzeptiert.
- Ein Anruf **öffnet nur**, er schließt nie. Wenn der Status unbekannt ist oder eine Störung vorliegt, öffnet ein Anruf nicht.
- Zwischen zwei Öffnungen per Anruf liegen mindestens 60 s. Nach 5 Öffnungen pro Stunde wird die Anrufsteuerung gesperrt und du bekommst eine Meldung. Beide Werte sind einstellbar.
- Die Variable *Anrufsteuerung aktiv* sperrt alle Anrufe, z. B. im Urlaub.
- Hinweis: Rufnummern lassen sich fälschen. Halte die Garagen-Rufnummer geheim und lass dir jede Öffnung melden.

## Variablen

Status, Steuerung (Öffnen/Schließen/Stopp/Lüftung), Position (geschätzt, %), Status verlässlich, Anrufsteuerung aktiv, Letzter Anrufer, Ereignisprotokoll (letzte 50 Einträge).

## PHP-Befehle

```php
GAR_Open($id);        // Öffnen
GAR_Close($id);       // Schließen
GAR_Stop($id);        // Stopp
GAR_Ventilate($id);   // Lüftungsposition
GAR_Toggle($id);      // Umschalten wie ein Taster
GAR_Impulse($id);     // Einzelimpuls
GAR_GetState($id);    // 0 Geschlossen, 1 Öffnet, 2 Offen, 3 Schließt, 4 Gestoppt, 5 Lüftung, 6 Unbekannt, 7 Störung
GAR_HandleCall($id, '01711234567', '5551234'); // Anruf aus einer anderen Quelle auswerten
```
