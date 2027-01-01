# Garagentor-Modul für IP-Symcon

Steuert ein Garagentor über einen HomeMatic-Schaltaktor (Impuls auf den Schalteingang des Antriebs), führt den Torzustand nach, öffnet bei Anrufen freigegebener Rufnummern über den FRITZ!Box-Anrufmonitor und fährt eine Lüftungsposition über die Laufzeit an.

Autor: Zerfasm · Version 1.6.12

Ausgelegt für: IP-Symcon 9, RaspberryMatic, HM-LC-Sw1-Pl-CT-R1, HomeMatic-Fensterkontakt, HM-PB-6-WM55. Mindestens IP-Symcon 7.1 (wegen der eigenen Kachel).

## Installation

**Variante A, Ordner kopieren:** Im Modulverzeichnis von Symcon einen Ordner `SymconGarage` anlegen und den Inhalt der ZIP-Datei hineinkopieren, sodass `library.json` direkt darin liegt (Linux/Raspberry Pi: `/var/lib/symcon/modules/`, Windows: `C:\ProgramData\Symcon\modules\`) und den Symcon-Dienst neu starten.

**Variante B, Git:** Den Ordner in ein Git-Repository legen und in der Konsole unter *Kern-Instanzen > Modules* (Modulverwaltung) mit der Repository-URL hinzufügen.

Danach: *Objekt hinzufügen > Instanz > Garagentor*. Symcon legt dabei automatisch einen *Client Socket* als übergeordnete Instanz an. Er wird für den Anrufmonitor benutzt.

## Einrichtung

1. **Anrufmonitor der FRITZ!Box einschalten:** An einem Telefon der FRITZ!Box `#96*5*` wählen. Danach lauscht die Box auf Port 1012.
2. **Geräte:** Den Schaltaktor-Kanal (HomeMatic-Instanz mit `STATE`) und die `STATE`-Variable des Fensterkontakts wählen. Standard: `false` = Tor zu. Falls es bei dir umgekehrt ist: *Sensor invertieren*.
3. **Anruf:** IP-Adresse der FRITZ!Box eintragen. Dann die Garagen-Rufnummer eintragen und die freigegebenen Rufnummern in die Liste aufnehmen. Format egal: `+49 171 …`, `0049171…` und `0171…` gelten als gleich.
4. **Taster und Handsender:** Für jede Taste des HM-PB-6-WM55 die Variable `PRESS_SHORT` oder `PRESS_LONG` des Kanals wählen und eine Aktion zuordnen. Vorschlag: Taste 1 Öffnen, Taste 2 Schließen, Taste 3 Lüftung, jeweils `PRESS_LONG` = Stopp. HomeMatic-Handsender kommen in die eigene Liste, siehe *Handsender*.
5. **Laufzeiten einlernen** (unten im Formular):
   - Tor ganz öffnen, dann *Laufzeit Zu messen*. Das Tor schließt. Sobald es ganz zu ist, *Endlage erreicht* klicken. Der Kontakt meldet „zu“ schon vor der echten Endlage, deshalb stoppt nur der Button die Messung. Dabei misst das Modul auch den *Nachlauf*, also wie lange das Tor nach „Kontakt zu“ noch fährt.
   - Tor schließen, dann *Laufzeit Auf messen*. Sobald das Tor ganz offen steht, *Endlage erreicht* klicken.
   - Die gemessene Zeit gilt sofort und steht danach im Feld *Laufzeit Auf* bzw. *Laufzeit Zu*. Du kannst sie dort auch von Hand anpassen.
6. **Lüftung:** *Lüftungsposition in Prozent der Laufzeit Auf* einstellen (1 bis 50 %) und mit dem Button *Lüftung* testen. 20 % sind bei 22 s Laufzeit 4,4 s Fahrt. Beim Update wird die bisherige Zeit in ms einmalig umgerechnet.
7. **Aktor-Prüfung (optional):** Unter *Geräte* die Variable `UNREACH` des Aktors wählen (Wartungskanal 0 des Geräts). Ist eine Duty-Cycle-Variable vorhanden, zum Beispiel eine Systemvariable der RaspberryMatic, kann auch sie gewählt werden. Ist der Aktor nicht erreichbar oder der Duty Cycle zu hoch, sendet das Modul keinen Impuls und meldet das sofort.
   Optional überwacht das Modul auch die Kontakte: `LOWBAT` (bei HmIP `LOW_BAT`) und `UNREACH` aus dem Wartungskanal 0 des Fensterkontakts wählen. Ist die Batterie schwach oder der Kontakt nicht erreichbar, kommt eine Meldung, und Wochenplan und Feuchte-Automatik starten nicht. Von Hand lässt sich das Tor weiter bedienen. Ist der Kontakt während einer automatischen Lüftung nicht erreichbar, schließt das Modul nicht von selbst, sondern meldet das. Gibt es den optionalen Kontakt ganz unten, wird er genauso überwacht. Die Zentrale bemerkt einen Ausfall des Kontakts unter Umständen erst mit Verzögerung.
8. **Benachrichtigung:** Die gewünschten Kanäle einschalten (Symcon-App über die Kachel-Visualisierung, Telegram, Pushover) und unter *Ereignisse* festlegen, wofür eine Nachricht kommen soll.

## Handsender

Unter *Taster* gibt es die Liste *Handsender*, zum Beispiel für den HM-RC-Sec4-3. Den Handsender zuerst an der Zentrale anlernen und in Symcon anlegen. Dann je Handsender eine Zeile:

- **Name:** frei wählbar, er steht im Ereignisprotokoll („Handsender …, Taste 2 kurz“).
- **Taste 1 bis 4:** die HomeMatic-Instanz des jeweiligen Kanals. Leere Felder sind nicht belegt.
- **Kurz drücken:** Standard *Einzelimpuls*. Er fährt auf oder zu, stoppt eine laufende Fahrt und fährt danach in die Gegenrichtung.
- **Lang drücken:** Standard *Lüftung*. Gehalten zählt das als ein Druck. Die Lüftung startet nur, wenn das Tor zu ist, sonst passiert nichts.
- **Aktiv:** Haken entfernen und *Übernehmen*, um einen verlorenen Handsender für dieses Modul zu sperren. Danach auch an der Zentrale ablernen.

Drücken zwei Handsender innerhalb von 2 Sekunden, zählt nur der erste. Auch derselbe Handsender kann erst 2 Sekunden nach dem Start wieder stoppen (siehe *Sicherheit*), außer du belegst eine Taste mit *Stopp*. Handsender brauchen, wie Taster, keine PIN. Wer einen hat, kann das Tor öffnen.

Anders als beim Handsender des Antriebs kennt das Modul hier jede Fahrt.

## Alexa-Ansagen

Mit dem Modul [Echo Remote](https://symcon.de/en/module-store/fonzo-ipsymconechoremote) sagt Alexa an, wenn das Tor *Geschlossen*, *Offen* oder in *Lüftung* ist. Die Texte für jede Position stellst du selbst ein. Ein leerer Text bedeutet keine Ansage. Bleibt das Tor offen, spricht Alexa die Erinnerungsansage zu denselben Zeiten wie die Meldung „Tor zu lange offen“ (eingestellt unter *Überwachung*). Platzhalter: `{minuten}` (Minuten seit dem Öffnen) und `{status}`. Wahlweise als Sprachausgabe oder als Durchsage mit Gong, auf mehreren Echos, mit optionaler Ruhezeit. Die Lautstärke stellst du global oder pro Echo ein (0 = nicht verändern). Danach wird auf Wunsch die vorherige Lautstärke wiederhergestellt. Zusätzlich kann ein eigenes Skript ausgeführt werden, das den Text in `$_IPS['TEXT']` bekommt.

## Kachel

Das Modul bringt eine eigene Kachel für die Kachel-Visualisierung mit. Zeichnung und Text wachsen mit der Kachelgröße mit. Sie zeigt das Tor mit der geschätzten Position, den Status, den letzten Anruf und den Geofence-Status. Sie hat Buttons für Öffnen, Schließen, Stopp und Lüftung und die Schalter *Anrufsteuerung*, *Anruf schließt*, *Alexa*, *Lüftungsplan* und (wenn Sensoren gewählt sind) *Feuchte-Automatik*. Die Schalter gibt es auch als Variablen, also auch für eigene Skripte und Automationen. Dafür in der Kachel-Visualisierung einfach die Garagentor-Instanz hinzufügen.

### PIN zum Öffnen (optional)

Unten im Formular kannst du eine PIN setzen (4 bis 12 Ziffern, empfohlen mindestens 6). Dann gilt in der Visualisierung:

- *Öffnen* und *Lüftung* fragen in der Kachel nach der PIN. *Schließen* und *Stopp* gehen weiter ohne PIN.
- Nach 5 falschen Eingaben ist das Öffnen in der Visualisierung für 5 Minuten gesperrt, bei weiteren Fehlversuchen für 15 und dann jeweils 60 Minuten. Du bekommst eine Meldung (Ereignis *Sicherheit*). Taster, Anruf und die Buttons im Formular gehen weiter.
- Die PIN wird nur als Hash gespeichert und lässt sich nicht anzeigen. Hast du sie vergessen, setze im Formular eine neue. Das hebt auch eine Sperre auf.
- Die Variable *Steuerung* öffnet dann nicht mehr direkt, weil sie keine PIN abfragen kann. Das gilt auch für Skripte oder Sprachassistenten, die diese Variable schalten. Eigene Skripte benutzen stattdessen `GAR_Open($id)` und `GAR_Ventilate($id)`.
- Die Schalter der Kachel (zum Beispiel *Lüftungsplan* und *Anrufsteuerung*) brauchen keine PIN.

Die PIN ergänzt das Passwort der Visualisierung, sie ersetzt es nicht.

## Geofence als zusätzliche Bedingung (optional)

Pro freigegebener Rufnummer kann in der Spalte *Bedingung* eine beliebige Variable gewählt werden. Der Anruf öffnet dann nur, wenn diese Variable `true` ist. Ist die Spalte leer, öffnet der Anruf nicht. Mit dem Haken *Ohne Bedingung öffnen (unsicher)* kannst du das pro Nummer erlauben. Weil sich Rufnummern fälschen lassen, ist der Haken ab Werk aus.

Einträge aus Versionen vor 1.6.4 ohne Bedingung funktionieren nach dem Update weiter. Das Modul setzt bei ihnen einmalig den Haken, zeigt im Formular unter *Anruf* einen roten Hinweis und schreibt einmal eine Warnung ins Protokoll.

 Taster, Kachel und Skripte funktionieren immer, auch ohne Geofence.

Das Modul hat dafür einen eigenen, abgesicherten Webhook, damit deine Alarmanlage unberührt bleibt:

1. Im Formular unter *Geofence-Webhook* aktivieren. Dann einen Benutzernamen und ein langes Passwort (20+ Zeichen) setzen, optional zusätzlich einen geheimen Token.
2. In EgiGeoZone eine neue Zone anlegen, zum Beispiel „Garage Nähe“ mit 300 bis 500 m Radius.
3. Als URL für Betreten und Verlassen die Connect-Adresse eintragen: `https://<deine-connect-adresse>/hook/garagentor_<InstanzID>` (mit Token: `...?token=<token>`). Die genaue Adresse steht im Formular. Benutzer und Passwort als Basic-Auth hinterlegen. Der Parameter `entry` (1 = betreten, 0 = verlassen) wird ausgewertet.
4. In der Rufnummernliste bei deiner Nummer als Bedingung die Variable *Geofence: in der Nähe* wählen.

So ist der Webhook abgesichert:
- Basic-Auth ist Pflicht. Ohne Passwort mit mindestens 12 Zeichen nimmt der Webhook nichts an. Der Vergleich ist zeitkonstant (`hash_equals`).
- Ein zusätzlicher geheimer Token in der URL ist möglich.
- Nach 5 Fehlversuchen in 15 Minuten wird dieser Absender für 15 Minuten gesperrt, mit Meldung an dich (höchstens eine Meldung in 15 Minuten). Andere Absender, also auch deine Handys in einem anderen Netz, sind davon nicht betroffen. Gespeichert werden höchstens 50 Absender.
- Wenn ein Zonenname eingetragen ist, werden nur Meldungen für diese Zone angenommen.
- Meldungen mit einem Zeitstempel älter als 10 Minuten werden verworfen. Das schützt gegen wiederholte, mitgeschnittene Anfragen.
- „In der Nähe“ kann sich nach einer einstellbaren Zeit automatisch zurücksetzen, falls ein „Verlassen“ verloren geht.
- Den Webhook nur über HTTPS (Symcon Connect) aufrufen, nie unverschlüsselt aus dem Internet.

## Lüftungs-Wochenplan

Unter *Lüftungs-Wochenplan* legst du beliebig viele Lüftungszeiten an: Wochentage, Startzeit (HH:MM) und Dauer in Minuten. Zur Startzeit fährt das Tor in die Lüftungsposition und nach Ablauf der Dauer wieder zu. Jeder Eintrag läuft höchstens einmal am Tag.

- Der Plan startet nur, wenn das Tor **zu** ist und seit mindestens 60 Sekunden ununterbrochen zu war. Ist es offen oder gestoppt, wird der Termin übersprungen und im Ereignisprotokoll vermerkt.
- Bedienst du das Tor in der Zwischenzeit selbst (Kachel, Taster, Anruf, Skript), verwirft das Modul das geplante Schließen. Es fährt dann nicht mehr von sich aus zu.
- Verlässt das Tor die Lüftungsposition auf anderem Weg, wird das geplante Schließen ebenfalls verworfen.
- Nach einem Neustart von Symcon wird ein geplantes Schließen fortgesetzt.
- Mit dem Schalter *Lüftungsplan* in der Kachel (Variable *Lüftungsplan aktiv*) setzt du den Plan aus, zum Beispiel im Urlaub.
- Optional kommt beim Start eine Meldung über die gewählten Kanäle.

### Feuchtesteuerung (optional)

Mit *Feuchtesteuerung* lüftet der Plan nur, wenn es wirklich etwas bringt. Die Dauer im Plan ist dann die Höchstdauer. Du wählst Temperatur und Feuchte innen (Garagensensor) und optional außen (zum Beispiel HmIP-STHO).

Der Plan startet nur, wenn
- die Feuchte innen mindestens den Startwert erreicht (Standard 65 %),
- es innen nicht kälter als die Mindesttemperatur ist (Standard 5 °C),
- und, mit Außensensor, die Außenluft um mindestens den eingestellten Wert trockener ist (Standard 1,0 g/m³ absolute Feuchte).

Das Tor schließt früher, wenn
- die Mindesttemperatur innen unterschritten wird (sofort),
- die Zielfeuchte erreicht ist (Standard 60 %) oder die Außenluft nicht mehr trockener ist. Beides wird erst nach der Mindest-Lüftungszeit geprüft (Standard 5 Minuten), damit kurze Schwankungen das Tor nicht gleich wieder schließen.

Verglichen wird die absolute Feuchte, weil kalte Außenluft mit 90 % relativer Feuchte oft trockener ist als warme Garagenluft mit 65 %. Übersprungene Termine und der Grund fürs Schließen stehen mit den Messwerten im Ereignisprotokoll. Die Kachel zeigt die aktuellen Werte.

### Feuchte-Automatik (ohne feste Termine)

Mit dem Schalter *Feuchte-Automatik* (Kachel oder Variable *Feuchte-Automatik aktiv*, Standard aus) prüft das Modul im eingestellten Abstand (Standard alle 30 Minuten) die Sensoren und lüftet, sobald die Werte passen. Es gelten dieselben Sensoren und Grenzwerte wie bei der Feuchtesteuerung. Dazu kommen:
- eine Höchstdauer pro Lüftung (Standard 15 Minuten),
- eine Mindestpause nach jeder Lüftung (Standard 60 Minuten),
- eine Liste erlaubter Zeiten mit Wochentagen, „Von“ und „Bis“ (beliebig viele Zeilen, Standard täglich 08:00 bis 20:00). Das frühere einzelne Zeitfenster wird beim Update als erste Zeile übernommen.

So gelten die Zeiten:
- Die Automatik **startet** nur innerhalb einer aktiven Zeile. Ohne gültige Zeile startet sie nie.
- „Bis“ gilt für den Start. Eine Lüftung, die kurz vorher beginnt, läuft noch zu Ende. Bei 15 Minuten Höchstdauer und 60 Sekunden Vorwarnung ist das Tor spätestens etwa 17 Minuten nach „Bis“ zu. Ausnahme: Das automatische Schließen ist ausgeschaltet oder wurde aus Sicherheitsgründen abgebrochen, dann kommt eine Meldung.
- Ein Zeitraum über Mitternacht (zum Beispiel 20:00 bis 06:00) gehört zu dem Tag, an dem er beginnt. `00:00` bis `24:00` ist der ganze Tag.
- Zu Beginn eines Zeitraums prüft das Modul sofort, danach im eingestellten Abstand.
- Zeilen ohne Wochentag oder mit ungültiger Uhrzeit werden ignoriert und im Ereignisprotokoll genannt.

Wie beim Wochenplan startet die Automatik nur, wenn das Tor **zu** ist und seit mindestens 60 Sekunden ununterbrochen zu war. Fährt das Tor oder steht es offen, sendet sie keinen Impuls.

### Bedienen während der Lüftung

- **Bedienung von Hand hat immer Vorrang.** Drückst du *Öffnen*, während das Tor gerade erst in die Lüftung anfährt, fährt es ohne weiteren Impuls ganz auf. In den ersten 2 Sekunden nach einem automatischen Start gilt das auch für *Umschalten* und *Einzelimpuls*.
- Nach einem Neustart von Symcon kommt vor dem automatischen Schließen immer eine neue Vorwarnung.
- Meldet der Kontakt beim geplanten Schließen plötzlich nicht mehr „zu“, bleibt das Tor in der Lüftung und du bekommst eine Meldung.
- Über Symcon (Kachel, Taster, Anruf, Skript): Das automatische Schließen entfällt. Das Tor bleibt, wo du es hingefahren hast, und fährt nie von selbst zurück in die Lüftung.
- Vor dem automatischen Schließen kommt eine Vorwarnung (Standard 60 Sekunden) per Push/Telegram/Pushover und, wenn Alexa an ist, als Ansage. Stopp oder ein anderer Befehl in dieser Zeit bricht das Schließen ab. Auch ein Anruf zum Öffnen bricht es ab.
- Unmittelbar vor dem Impuls prüft das Modul noch einmal: Tor in Lüftungsposition, Sperrvariable nicht aktiv (optional, z. B. Bewegungsmelder an der Einfahrt) und, nur wenn der Geofence genutzt wird, niemand in der Nähe. Sonst schließt es nicht, sondern meldet „Lüftung beendet, Tor bleibt offen“.
- *Nach der Lüftung automatisch schließen* lässt sich ausschalten. Dann meldet das Modul nur, dass die Lüftung vorbei ist.
- Den Handsender des Antriebs oder einen Taster direkt am Antrieb sieht das Modul nur, wenn das Tor am Kontakt vorbeifährt (siehe unten). Steht das Tor dadurch schon in Lüftung, zeigt das Modul aber „Geschlossen“, schließt der erste Impuls, und der zweite kann das Tor ganz öffnen. Genauso öffnet der Schließ-Impuls am Ende der Lüftung das Tor, wenn es vorher mit dem Handsender des Antriebs schon zugefahren wurde. Sobald der Kontakt das Auffahren meldet, warnt das Modul über das Ereignis *Störung* und, wenn Alexa an ist, als Ansage. Es sendet keinen Impuls nach, das Tor bleibt also offen, bis du es schließt. Ein Kontakt ganz unten verhindert beide Fälle.

Jeder Impuls an den Aktor steht mit Uhrzeit im Ereignisprotokoll („Impuls gesendet“). So lässt sich jederzeit nachvollziehen, ob eine Fahrt vom Modul kam.

## Meldung „Tor zu lange offen“

Steht das Tor länger als die eingestellte Zeit offen (Lüftung zählt mit), kommt eine Meldung über alle aktiven Kanäle (Symcon-App, Telegram, Pushover und Alexa). Danach erinnert das Modul im eingestellten Abstand bis zur eingestellten Anzahl, solange das Tor nicht zu ist. Nach einem Neustart von Symcon läuft die Überwachung dort weiter, wo sie war. Eine bereits fällige Meldung kommt dann nach wenigen Sekunden.

## Überwachung der FRITZ!Box-Verbindung

Fällt die Verbindung zum Anrufmonitor weg, etwa nach einem Neustart der FRITZ!Box, kommt eine Meldung, und das Modul versucht jede Minute neu zu verbinden. Steht die Verbindung wieder, kommt ebenfalls eine Meldung.

Benachrichtigungen (Symcon-App, Telegram, Pushover) werden im Hintergrund verschickt und verzögern nie einen Impuls.

## Wie das Modul den Torzustand kennt

Der Aktor gibt nur Impulse, deshalb führt das Modul einen Zustandsautomaten: Geschlossen, Öffnet, Offen, Schließt, Gestoppt, Lüftung, Unbekannt, Störung. Es merkt sich die letzte Fahrtrichtung und berechnet daraus, wie viele Impulse ein Befehl braucht (Impulsfolge Auf-Stopp-Zu-Stopp). Die Position läuft über die Laufzeit und wird am Kontakt richtiggestellt.

**Der Kontakt als Marke.** Er sitzt an einer festen Stelle. Bei vollen Fahrten lernt das Modul, wann das Tor dort vorbeifährt (mittlerer Wert der letzten 5 Fahrten, Anzeige unter *Aktive Laufzeiten*).
- *Geschlossen* gilt erst, wenn die Laufzeit abgelaufen ist **und** der Kontakt „zu“ meldet. Bleibt die Meldung aus (plus Toleranz), gibt es eine Störung.
- *Offen* gilt, wenn die Laufzeit abgelaufen ist und der Kontakt „nicht zu“ meldet.
- Beim Auffahren zählt ein kurzes „zu“ nicht, solange das Tor noch unter der Marke sein kann. Bleibt der Kontakt auf „zu“, meldet das Modul, dass das Tor nicht aufgefahren ist. Es sendet keine Impulse von selbst nach.
- Meldet der Kontakt beim Schließen länger als 3 Sekunden wieder „nicht zu“, ist das Tor wieder aufgefahren (Lichtschranke oder Hindernis). Dann kommt eine Meldung.
- Meldet er in der Lüftung länger als 3 Sekunden „nicht zu“, fährt das Tor weiter auf. Auch dann kommt eine Meldung.
- Bei unbekanntem Status dient er als Referenz: Das Modul gibt Impulse, bis der Kontakt „zu“ meldet.

**Optional: zweiter Kontakt ganz unten.** Er meldet nur „ganz zu“ und wird unter *Geräte* gewählt. Damit gilt *Geschlossen* nur, wenn er es bestätigt. Fährt jemand das Tor mit dem Handsender des Antriebs in die Lüftung, erkennt das Modul das und setzt den Status auf *Lüftung*. Wochenplan und Feuchte-Automatik starten nur, wenn er „ganz zu“ meldet.

| Befehl | Aus Zustand | Impulse |
| --- | --- | --- |
| Öffnen | Geschlossen | 1 |
| Öffnen | Lüftung / Gestoppt nach Auf | 3 (Zu, Stopp, Auf) |
| Schließen | Offen / Lüftung | 1 |
| Schließen | Öffnet | 2 (Stopp, Zu) |
| Lüftung | Geschlossen | 2 (Auf, nach X s Stopp) |
| Lüftung | sonst | keiner, die Lüftung startet nur aus „Geschlossen“ |
| Schließen | Unbekannt / Störung | Referenzfahrt: bis zu 4 Impulse, bis der Kontakt „zu“ meldet |

Wird das Tor direkt am Antrieb bewegt (Handsender des Antriebs, Wandtaster), erkennt das Modul das, sobald es am Kontakt vorbeifährt. Fahrten nur oberhalb oder nur unterhalb davon kann es nicht sehen. Dann den Status unten im Formular korrigieren oder das Tor einmal schließen.

Hinweis zur Lüftung: Liegt die Lüftungsposition so tief, dass der Kontakt noch „zu“ meldet, merkt sich das Modul das. Ein Neustart, „Übernehmen“ im Formular oder ein Neuverbinden der FRITZ!Box setzt den Status dann nicht mehr fälschlich auf „Geschlossen“. Ändert sich der Status beim Neustart wegen des Kontakts, steht das im Ereignisprotokoll.

## Schutz nach Stromausfall

Manche Antriebe kennen nach einem Stromausfall ihre Position nicht mehr und fahren beim nächsten Impuls anders als erwartet. Bei Verdacht auf einen Ausfall sperrt das Modul deshalb die Lüftung: Automatik, Wochenplan und von Hand. Öffnen, Schließen und Stopp gehen weiter. Steht das Tor gerade in der Lüftung, schließt es nicht von selbst, sondern du bekommst eine Meldung.

**Wieder frei** ist die Lüftung, wenn das Tor über das Modul einmal ganz auf und danach ohne Unterbrechung ganz zu gefahren ist. Der Kontakt muss dabei „zu“ melden, und zwar etwa zur gewohnten Zeit. Fahrten mit dem Handsender des Antriebs zählen nicht. Bleib bei diesen Fahrten beim Tor. Ob es wirklich ganz oben war, kann das Modul nur aus der Laufzeit schließen. Im Formular lässt sich die Sperre auch von Hand aufheben.

**Als Verdacht gilt:**
- Der Aktor meldet seinen Status, ohne dass das Modul einen Impuls gesendet hat. HomeMatic-Schaltaktoren tun das, wenn sie wieder Strom bekommen.
- Die `UNREACH`-Variable des Aktors wird wahr (falls gewählt).
- Symcon wurde nicht ordentlich beendet, also durch Stromausfall oder Absturz. Ein normaler Neustart zählt nicht.
- Eine frei wählbare Variable meldet einen Ausfall, zum Beispiel von einer USV.
- Du drückst im Formular *Stromausfall melden*.

**Nicht erkannt wird ein Ausfall unter anderem, wenn**
- nur der Antrieb stromlos war, der Aktor aber nicht (anderer Stromkreis, Stecker gezogen),
- die Statusmeldung des Aktors verloren geht, zum Beispiel weil Zentrale oder Symcon noch starten, und auch kein anderes Anzeichen zutrifft,
- der Ausfall nur die Garage trifft, während Symcon gerade neu startet (in den ersten 5 Minuten zählen Statusmeldungen des Aktors nicht), oder kurz nach einem Impuls des Moduls (30 Sekunden),
- der Rechner kurz nach dem Start von Symcon wieder ausfällt, bevor Symcon seine Einstellungen gespeichert hat (Standard alle 10 Minuten).

Umgekehrt kann auch eine Funkstörung oder ein Neustart der Zentrale die Sperre auslösen. Passiert das zu oft, schalte *Statusmeldung des Aktors* aus. Prüfe nach der Einrichtung einmal, ob es bei dir funktioniert: Sicherung der Garage bei geschlossenem Tor für eine Minute ausschalten. Kurz danach muss „Verdacht auf Stromausfall“ im Ereignisprotokoll stehen.

## Datenschutz

- Fremde Rufnummern erscheinen in *Letzter Anrufer*, im Ereignisprotokoll, in Benachrichtigungen und in der Debug-Ausgabe des Moduls nur mit den letzten 3 Ziffern, zum Beispiel `***567`. Bei freigegebenen Nummern steht nur der Name.
- Beim Update auf 1.6.4 werden bereits gespeicherte Nummern im Ereignisprotokoll und in *Letzter Anrufer* einmalig verdeckt. Schon verschickte Nachrichten und Werte in einem Symcon-Archiv kann das Modul nicht ändern.
- Protokolleinträge werden nach einer einstellbaren Zeit gelöscht (*Überwachung > Protokolleinträge löschen nach*, Standard 30 Tage). *Letzter Anrufer* wird nach derselben Zeit geleert.
- **Neue Nummer anlernen:** Unten im Formular *Anlernmodus starten* und mit dem neuen Telefon die Garagen-Rufnummer anrufen. Die volle Nummer steht dann 10 Minuten lang im Formular und in *Letzter Anrufer*, nicht aber im Protokoll oder in Nachrichten. Danach verdeckt das Modul sie wieder.
- Die Debug-Ausgabe des übergeordneten *Client Socket* gehört zu Symcon und zeigt die Rohdaten der FRITZ!Box.

## Sicherheit

- **Lüftung nur aus geschlossenem Tor:** Fährt das Tor oder steht es offen, sendet *Lüftung* keinen Impuls. Ausnahme: Hat der Handsender des Antriebs das Tor gestartet, hält das Modul es bis zum Kontakt noch für geschlossen. *Lüftung* würde es in dieser Zeit stoppen und wieder zufahren. Zum Rausfahren deshalb einen Weg über das Modul benutzen.
- **Sperre gegen Doppelauslösung:** Nach jedem Befehl, der das Tor bewegt, nimmt das Modul 2 Sekunden lang keinen weiteren Befehl an, egal auf welchem Weg (Kachel, Taster, Handsender, Anruf, Skript, Formular). Ignorierte Befehle stehen im Ereignisprotokoll. *Stopp* geht immer. Ein automatischer Start durch Wochenplan oder Feuchte-Automatik sperrt die Bedienung von Hand nicht. Läuft gerade noch ein Impuls, wartet der nächste, bis er vorbei ist (höchstens Impulsdauer + 0,5 s), damit der Antrieb ihn als eigenen Impuls erkennt. Handsender und Taster, die direkt am Antrieb hängen, kann das Modul nicht sperren.
- Nur Anrufe auf die Garagen-Rufnummer zählen. Ist keine eingetragen, wertet das Modul Anrufe auf alle deine Rufnummern aus. Dann warnt ein roter Hinweis im Formular unter *Anruf* und ein Eintrag im Protokoll. Unterdrückte und unbekannte Nummern werden nie akzeptiert.
- Standardmäßig **öffnet ein Anruf nur**. Optional: Mit dem Schalter *Anruf darf schließen* (Kachel oder Variable) und der Spalte *Darf schließen* schließt ein Anruf das offene Tor (auch aus Lüftung oder Gestoppt), aber nur für die Nummern, bei denen das angehakt ist. Jede Schließung per Anruf wird gemeldet, die Lichtschranke sichert weiter ab. Wenn der Status unbekannt ist oder eine Störung vorliegt, passiert per Anruf nichts.
- Zwischen zwei Öffnungen per Anruf liegen mindestens 60 s. Nach 5 Öffnungen pro Stunde wird die Anrufsteuerung gesperrt und du bekommst eine Meldung. Beide Werte sind einstellbar.
- Die Visualisierung kann nur die Bedienung und die Schalter der Kachel auslösen. Test, Einlernen, Statuskorrektur, *Protokoll leeren* und die Schutzeinstellungen gehen nur aus dem Konfigurationsformular. Kommt dort der Hinweis, das Formular neu zu öffnen, war es noch von vor einem Neustart offen.
- Die Variable *Anrufsteuerung aktiv* sperrt alle Anrufe, z. B. im Urlaub.
- Hinweis: Rufnummern lassen sich fälschen. Deshalb öffnen neue Einträge nur zusammen mit einer Bedingung, zum Beispiel dem Geofence. Halte die Garagen-Rufnummer geheim und lass dir jede Öffnung melden.

## Variablen

Status, Steuerung (Öffnen/Schließen/Stopp/Lüftung), Position (geschätzt, %), Status verlässlich, Kontakt Garagentor (Zu/Nicht zu, gespiegelt vom Kontaktsensor), Anrufsteuerung aktiv, Anruf schließt, Alexa aktiv, Lüftungsplan aktiv, Feuchte-Automatik aktiv, Geofence: in der Nähe, Letzter Anrufer, Ereignisprotokoll (Anzahl der Einträge unter „Überwachung“ einstellbar, 5 bis 500, Standard 50; Löschung nach Tagen, Standard 30).

## PHP-Befehle

```php
GAR_Open($id);        // Öffnen
GAR_Close($id);       // Schließen
GAR_Stop($id);        // Stopp
GAR_Ventilate($id);   // Lüftungsposition (nur wenn das Tor zu ist)
GAR_Toggle($id);      // Umschalten wie ein Taster
GAR_Impulse($id);     // Einzelimpuls
GAR_GetState($id);    // 0 Geschlossen, 1 Öffnet, 2 Offen, 3 Schließt, 4 Gestoppt, 5 Lüftung, 6 Unbekannt, 7 Störung
GAR_HandleCall($id, '01711234567', '5551234'); // Anruf aus einer anderen Quelle auswerten
```

`GAR_TimerEvent` gehört zu den internen Timern des Moduls und ist nicht für eigene Skripte gedacht.
