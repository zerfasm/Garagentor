<?php

declare(strict_types=1);

/**
 * Garagentor-Modul für IP-Symcon
 *
 * Steuert ein Garagentor über einen HomeMatic-Schaltaktor (Impuls auf den Schalteingang
 * des Antriebs), führt den Torzustand über einen Zustandsautomaten nach (Impulsfolge
 * Auf-Stopp-Zu-Stopp, Laufzeiten, Kontaktsensor "zu" als Referenz), öffnet bei Anrufen
 * freigegebener Rufnummern (FRITZ!Box-Anrufmonitor) und fährt eine Lüftungsposition
 * über die Laufzeit an.
 */
class Garagentor extends IPSModule
{
    // Zustände
    private const ST_CLOSED = 0;
    private const ST_OPENING = 1;
    private const ST_OPEN = 2;
    private const ST_CLOSING = 3;
    private const ST_STOPPED = 4;
    private const ST_VENT = 5;
    private const ST_UNKNOWN = 6;
    private const ST_FAULT = 7;

    private const STATE_NAMES = [
        self::ST_CLOSED  => 'Geschlossen',
        self::ST_OPENING => 'Öffnet',
        self::ST_OPEN    => 'Offen',
        self::ST_CLOSING => 'Schließt',
        self::ST_STOPPED => 'Gestoppt',
        self::ST_VENT    => 'Lüftung',
        self::ST_UNKNOWN => 'Unbekannt',
        self::ST_FAULT   => 'Störung',
    ];

    // Befehle (Werte der Variable "Steuerung" und der Taster-Aktionen)
    private const CMD_OPEN = 1;
    private const CMD_CLOSE = 2;
    private const CMD_STOP = 3;
    private const CMD_VENT = 4;
    private const CMD_TOGGLE = 5;
    private const CMD_IMPULSE = 6;

    // Antriebslogik
    private const MODE_OPEN_STOP_CLOSE_STOP = 0;
    private const MODE_OPEN_CLOSE = 1;

    // Impulsmethode
    private const IMPULSE_ON_TIME = 0;
    private const IMPULSE_ON_OFF = 1;

    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    private const BUTTON_DEBOUNCE = 1.0;
    // Nur diese Aktionen darf die Visualisierung auslösen, alle anderen brauchen den Formularschlüssel
    private const VISU_ACTIONS = ['Control', 'OpenPin', 'CallControl', 'CallCloseActive', 'AlexaActive', 'VentPlanActive', 'HumAutoActive'];
    // Handsender (Sekunden): Pause, ab der ein langer Druck als neu gilt, und gemeinsame Sperre
    private const REMOTE_HOLD = 3.0;
    private const REMOTE_LOCK = 2.0;
    // Gemeinsame Sperre aller Wege nach einem Befehl, der das Tor bewegt (Sekunden). Stopp ist frei.
    private const COMMAND_LOCK = 2.0;
    // Mindestpause zwischen dem Ende eines Impulses und dem nächsten Befehl (ms)
    private const IMPULSE_GAP_MS = 500;
    // Wochenplan und Feuchte-Automatik: Nur diese Quellen fahren von selbst. Sie starten erst,
    // wenn das Tor so lange (Sekunden) ununterbrochen zu ist. Bedienung von Hand hat Vorrang.
    private const AUTO_SOURCES = ['Wochenplan', 'Feuchte-Automatik'];
    private const AUTO_REST = 60;
    private const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    // Schutz nach Stromausfall: erst ganz auf, dann ganz zu, danach ist die Lüftung wieder frei
    private const POWER_OK = 0;
    private const POWER_NEED_OPEN = 1;
    private const POWER_NEED_CLOSE = 2;
    // Meldungen des Aktors gelten als eigene, solange der letzte Impuls nicht länger her ist (s)
    private const ACTOR_ECHO = 30;
    // So lange nach dem Start von Symcon werden Statusmeldungen des Aktors nicht gewertet (s)
    private const ACTOR_STARTUP = 300;

    // Geofence-Webhook: Sperre je Absender
    private const HOOK_MAX_FAILS = 5;
    private const HOOK_WINDOW = 900;
    private const HOOK_MAX_SENDERS = 50;

    // PIN für die Visualisierung: Fehlversuche und ansteigende Sperrzeiten in Sekunden
    private const PIN_MAX_FAILS = 5;
    private const PIN_LOCK_STEPS = [300, 900, 3600];

    // Sensormarke: Beruhigungszeit für den flackernden Sensor, Entprellen des unteren Kontakts (ms)
    private const SETTLE_MS = 3000;
    private const BOTTOM_MS = 1000;

    // Anlernmodus für neue Rufnummern (Sekunden)
    private const TEACH_SECONDS = 600;

    // ------------------------------------------------------------------
    // Lebenszyklus
    // ------------------------------------------------------------------

    public function Create()
    {
        parent::Create();

        // Geräte
        $this->RegisterPropertyInteger('ActorID', 0);
        $this->RegisterPropertyInteger('ImpulseMethod', self::IMPULSE_ON_TIME);
        $this->RegisterPropertyInteger('ImpulseMs', 500);
        $this->RegisterPropertyInteger('SensorID', 0);
        $this->RegisterPropertyBoolean('SensorInvert', false);
        // Optional: zweiter Kontakt ganz unten, meldet nur "ganz zu"
        $this->RegisterPropertyInteger('SensorBottomID', 0);
        $this->RegisterPropertyBoolean('SensorBottomInvert', false);
        $this->RegisterPropertyInteger('UnreachID', 0);
        $this->RegisterPropertyInteger('DutyCycleID', 0);
        $this->RegisterPropertyInteger('DutyCycleMax', 80);
        // Überwachung der Kontakte (Wartungskanal 0)
        $this->RegisterPropertyInteger('SensorLowBatID', 0);
        $this->RegisterPropertyInteger('SensorUnreachID', 0);
        $this->RegisterPropertyInteger('SensorBottomLowBatID', 0);
        $this->RegisterPropertyInteger('SensorBottomUnreachID', 0);
        // Schutz nach Stromausfall
        $this->RegisterPropertyBoolean('PowerGuard', true);
        $this->RegisterPropertyBoolean('PowerActorSignal', true);
        $this->RegisterPropertyInteger('PowerVarID', 0);
        $this->RegisterPropertyBoolean('PowerVarInvert', false);

        // Antrieb
        $this->RegisterPropertyInteger('DriveMode', self::MODE_OPEN_STOP_CLOSE_STOP);
        $this->RegisterPropertyInteger('PauseMs', 1500);
        $this->RegisterPropertyInteger('RuntimeOpen', 15000);
        $this->RegisterPropertyInteger('RuntimeClose', 15000);
        $this->RegisterPropertyInteger('ToleranceMs', 5000);
        $this->RegisterPropertyInteger('ConfirmMs', 8000);
        $this->RegisterPropertyInteger('SensorLeadMs', 1500);

        // Lüftung
        // Prozent der Laufzeit Auf; 0 = noch nicht aus VentMs (bis 1.6.4) übernommen
        $this->RegisterPropertyInteger('VentPercent', 0);
        $this->RegisterPropertyInteger('VentMs', 3000);
        $this->RegisterPropertyInteger('LatencyMs', 0);

        // Anruf
        $this->RegisterPropertyString('FritzHost', '');
        $this->RegisterPropertyInteger('FritzPort', 1012);
        $this->RegisterPropertyString('TargetNumbers', '');
        $this->RegisterPropertyString('CountryCode', '49');
        $this->RegisterPropertyString('Whitelist', '[]');
        $this->RegisterPropertyInteger('CallMinInterval', 60);
        $this->RegisterPropertyInteger('CallMaxPerHour', 5);
        $this->RegisterPropertyBoolean('CallMayClose', false);

        // Taster
        $this->RegisterPropertyString('Buttons', '[]');
        // Handsender: je Zeile Name, bis zu 4 Tasten-Kanäle, Aktion kurz und lang
        $this->RegisterPropertyString('Remotes', '[]');

        // Überwachung
        $this->RegisterPropertyInteger('OpenTooLongMin', 30);
        $this->RegisterPropertyInteger('OpenTooLongRepeatMin', 15);
        $this->RegisterPropertyInteger('OpenTooLongRepeatCount', 3);
        $this->RegisterPropertyString('NightFrom', '22:00');
        $this->RegisterPropertyString('NightTo', '06:00');

        // Geofence-Webhook (z. B. EgiGeoZone)
        $this->RegisterPropertyBoolean('GeofenceEnabled', false);
        $this->RegisterPropertyString('GeofenceUser', '');
        $this->RegisterPropertyString('GeofencePassword', '');
        $this->RegisterPropertyString('GeofenceToken', '');
        $this->RegisterPropertyString('GeofenceZone', '');
        $this->RegisterPropertyInteger('GeofenceMaxAge', 600);
        $this->RegisterPropertyInteger('GeofenceTimeoutMin', 0);

        // Lüftungs-Wochenplan
        $this->RegisterPropertyString('VentSchedule', '[]');
        $this->RegisterPropertyInteger('LogSize', 50);
        $this->RegisterPropertyInteger('LogDays', 30);
        // Feuchtesteuerung für den Wochenplan
        $this->RegisterPropertyBoolean('HumControl', false);
        $this->RegisterPropertyInteger('HumInTempID', 0);
        $this->RegisterPropertyInteger('HumInHumID', 0);
        $this->RegisterPropertyInteger('HumOutTempID', 0);
        $this->RegisterPropertyInteger('HumOutHumID', 0);
        $this->RegisterPropertyFloat('HumStart', 65.0);
        $this->RegisterPropertyFloat('HumTarget', 60.0);
        $this->RegisterPropertyFloat('HumTempMin', 5.0);
        $this->RegisterPropertyFloat('HumAbsDiff', 1.0);
        $this->RegisterPropertyInteger('HumMinVentMin', 5);
        // Feuchte-Automatik ohne feste Termine
        $this->RegisterPropertyInteger('HumAutoInterval', 30);
        $this->RegisterPropertyInteger('HumAutoMaxMin', 15);
        $this->RegisterPropertyInteger('HumAutoPauseMin', 60);
        $this->RegisterPropertyString('HumAutoTimes', '[]');
        // Bis 1.6.8 ein einzelnes Zeitfenster, wird einmalig in HumAutoTimes übernommen
        $this->RegisterPropertyString('HumAutoFrom', '08:00');
        $this->RegisterPropertyString('HumAutoTo', '20:00');
        // Absicherung automatisches Schließen nach Lüftung
        $this->RegisterPropertyBoolean('VentAutoClose', true);
        $this->RegisterPropertyInteger('VentWarnSec', 60);
        $this->RegisterPropertyString('VentWarnText', 'Achtung, das Garagentor schließt gleich.');
        $this->RegisterPropertyBoolean('VentNoCloseNearby', true);
        $this->RegisterPropertyInteger('VentCloseBlockID', 0);

        // Alexa-Ansagen (Echo Remote)
        $this->RegisterPropertyBoolean('AlexaEnabled', false);
        $this->RegisterPropertyString('AlexaDevices', '[]');
        $this->RegisterPropertyInteger('AlexaMode', 0);
        $this->RegisterPropertyInteger('AlexaVolume', 0);
        $this->RegisterPropertyBoolean('AlexaRestoreVolume', true);
        $this->RegisterPropertyInteger('AlexaScriptID', 0);
        $this->RegisterPropertyString('AlexaTextClosed', 'Das Garagentor ist geschlossen.');
        $this->RegisterPropertyString('AlexaTextOpen', 'Das Garagentor ist offen.');
        $this->RegisterPropertyString('AlexaTextVent', 'Das Garagentor steht in Lüftungsposition.');
        $this->RegisterPropertyString('AlexaTextRepeat', 'Achtung, das Garagentor ist seit {minuten} Minuten offen.');
        $this->RegisterPropertyInteger('AlexaRepeatMin', 10);
        $this->RegisterPropertyInteger('AlexaRepeatCount', 3);
        $this->RegisterPropertyBoolean('AlexaRepeatVent', true);
        $this->RegisterPropertyString('AlexaQuietFrom', '');
        $this->RegisterPropertyString('AlexaQuietTo', '');

        // Benachrichtigungskanäle
        $this->RegisterPropertyBoolean('PushEnabled', false);
        $this->RegisterPropertyInteger('PushVisuID', 0);
        $this->RegisterPropertyBoolean('TelegramEnabled', false);
        $this->RegisterPropertyString('TelegramToken', '');
        $this->RegisterPropertyString('TelegramChatID', '');
        $this->RegisterPropertyBoolean('PushoverEnabled', false);
        $this->RegisterPropertyString('PushoverToken', '');
        $this->RegisterPropertyString('PushoverUser', '');

        // Benachrichtigungsereignisse
        $this->RegisterPropertyBoolean('NotifyCallOpen', true);
        $this->RegisterPropertyBoolean('NotifyCallRejected', false);
        $this->RegisterPropertyBoolean('NotifyRateLimit', true);
        $this->RegisterPropertyBoolean('NotifyOpenTooLong', true);
        $this->RegisterPropertyBoolean('NotifyFault', true);
        $this->RegisterPropertyBoolean('NotifyNight', true);
        $this->RegisterPropertyBoolean('NotifyExternal', false);
        $this->RegisterPropertyBoolean('NotifyMovement', false);
        $this->RegisterPropertyBoolean('NotifySecondFactor', true);
        $this->RegisterPropertyBoolean('NotifyConnection', true);
        $this->RegisterPropertyBoolean('NotifyVentPlan', true);

        // Laufzeitdaten
        $this->RegisterAttributeInteger('Direction', -1);
        $this->RegisterAttributeFloat('PositionStart', 0.0);
        $this->RegisterAttributeFloat('MotionStart', 0.0);
        $this->RegisterAttributeFloat('LastImpulse', 0.0);
        $this->RegisterAttributeFloat('CommandAt', 0.0);
        $this->RegisterAttributeBoolean('CommandAuto', false); // letzter Befehl kam von Plan/Automatik
        $this->RegisterAttributeFloat('SeqDue', 0.0);
        $this->RegisterAttributeInteger('SeqWaitMs', 0);
        $this->RegisterAttributeString('Sequence', '[]');
        $this->RegisterAttributeInteger('SeqGoal', 0);
        // Sensormarke: laufende Messung und die letzten Fahrzeiten (ms) bis zum Umschalten
        $this->RegisterAttributeString('MarkRun', '');
        $this->RegisterAttributeFloat('MarkAt', 0.0);
        $this->RegisterAttributeString('MarkUp', '[]');
        $this->RegisterAttributeString('MarkDown', '[]');
        $this->RegisterAttributeBoolean('External', false);
        // Zeitpunkt des letzten Schließ-Impulses, bei dem das Tor unter der Marke stand
        $this->RegisterAttributeFloat('LowCloseAt', 0.0);
        $this->RegisterAttributeFloat('SeqDeadline', 0.0);
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeString('CallHistory', '[]');
        $this->RegisterAttributeString('LearnMode', '');
        $this->RegisterAttributeInteger('LearnedOpen', 0);
        $this->RegisterAttributeInteger('LearnedClose', 0);
        $this->RegisterAttributeInteger('LearnedLead', 0);
        $this->RegisterAttributeFloat('LearnSensorAt', 0.0);
        $this->RegisterAttributeFloat('LearnStart', 0.0);
        $this->RegisterAttributeString('ButtonTimes', '{}');
        $this->RegisterAttributeFloat('RemoteAt', 0.0);
        $this->RegisterAttributeInteger('RemoteRow', -1);
        $this->RegisterAttributeBoolean('ConnectionLost', false);
        $this->RegisterAttributeString('HookSenders', '{}');
        $this->RegisterAttributeInteger('HookNotified', 0);
        // PIN für die Visualisierung (nur als Hash) und Fehlversuche
        $this->RegisterAttributeString('PinHash', '');
        $this->RegisterAttributeString('PinState', '{}');
        // Anlernmodus und Datenschutz
        $this->RegisterAttributeInteger('TeachUntil', 0);
        $this->RegisterAttributeString('TeachCaller', '');
        $this->RegisterAttributeInteger('LastCallerAt', 0);
        $this->RegisterAttributeBoolean('NumbersMasked', false);
        $this->RegisterAttributeBoolean('ConditionMigrated', false);
        $this->RegisterAttributeBoolean('TargetWarned', false);
        $this->RegisterAttributeInteger('AlexaRepeats', 0);
        $this->RegisterAttributeFloat('OpenSince', 0.0);
        $this->RegisterAttributeInteger('OpenNotifyCount', 0);
        $this->RegisterAttributeFloat('OpenNotifyLast', 0.0);
        $this->RegisterAttributeBoolean('AlexaRepeatMigrated', false);
        $this->RegisterAttributeString('ScheduleDone', '{}');
        $this->RegisterAttributeFloat('VentCloseAt', 0.0);
        $this->RegisterAttributeFloat('PlanVentStart', 0.0);
        $this->RegisterAttributeBoolean('VentByAuto', false);
        $this->RegisterAttributeBoolean('VentCloseWarned', false);
        // Kontaktstand beim Erreichen einer Halteposition (Lüftung kann noch im "zu"-Bereich des Kontakts liegen)
        $this->RegisterAttributeBoolean('StandContact', false);
        $this->RegisterAttributeFloat('LastAutoVentEnd', 0.0);
        $this->RegisterAttributeBoolean('HumTimesMigrated', false);
        // Überwachung der Kontakte: gemeldete Störung und Zeitpunkt der letzten Nachricht
        $this->RegisterAttributeString('ContactFault', '');
        $this->RegisterAttributeInteger('ContactFaultAt', 0);
        $this->RegisterAttributeString('ContactTold', '');
        // Schutz nach Stromausfall
        $this->RegisterAttributeInteger('PowerLock', self::POWER_OK);
        $this->RegisterAttributeString('PowerReason', '');
        $this->RegisterAttributeBoolean('PowerNotify', false);
        $this->RegisterAttributeBoolean('CleanStop', true); // false, solange Symcon läuft
        $this->RegisterAttributeFloat('KernelAt', 0.0);
        $this->RegisterAttributeFloat('ActorForeignAt', 0.0);

        // Timer (rufen TimerEvent mit dem Timernamen auf)
        foreach (['SequenceTimer', 'MotionTimer', 'ConfirmTimer', 'PositionTimer', 'OpenTooLongTimer', 'ImpulseOffTimer', 'ReconnectTimer', 'NearbyTimer', 'PersistTimer', 'AlexaTimer', 'SafetyTimer', 'ScheduleTimer', 'VentCloseTimer', 'HumAutoTimer', 'LogTimer', 'TeachTimer', 'SettleTimer', 'BottomTimer', 'PowerTimer'] as $timer) {
            $this->RegisterTimer($timer, 0, 'GAR_TimerEvent($_IPS[\'TARGET\'], \'' . $timer . '\');');
        }

        $this->RequireParent(self::CLIENT_SOCKET);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage(0, IPS_KERNELSHUTDOWN);

        // Eigene Kachel für die Kachel-Visualisierung (HTML-SDK, ab Symcon 7.1)
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $skipInit = $this->GetBuffer('SkipInit') === '1';
        $this->SetBuffer('SkipInit', '');

        $this->registerProfiles();

        $this->RegisterVariableInteger('Status', 'Status', 'GAR.Status', 10);
        $this->RegisterVariableInteger('Control', 'Steuerung', 'GAR.Control', 20);
        $this->EnableAction('Control');
        $this->RegisterVariableInteger('Position', 'Position (geschätzt)', 'GAR.Percent', 30);
        $this->RegisterVariableBoolean('StateSafe', 'Status verlässlich', '', 40);
        $this->RegisterVariableBoolean('Contact', 'Kontakt Garagentor', 'GAR.Contact', 45);
        $this->SetValue('Contact', $this->sensorClosed());
        $this->RegisterVariableBoolean('CallControl', 'Anrufsteuerung aktiv', '~Switch', 50);
        $this->EnableAction('CallControl');
        // Schalter für Kachel/Visualisierung; beim ersten Anlegen aus der alten Formular-Einstellung übernehmen
        $newAlexa = @$this->GetIDForIdent('AlexaActive') === false;
        $newClose = @$this->GetIDForIdent('CallCloseActive') === false;
        $this->RegisterVariableBoolean('AlexaActive', 'Alexa-Ansagen aktiv', '~Switch', 51);
        $this->EnableAction('AlexaActive');
        $this->RegisterVariableBoolean('CallCloseActive', 'Anruf darf schließen', '~Switch', 52);
        $this->EnableAction('CallCloseActive');
        $newPlan = @$this->GetIDForIdent('VentPlanActive') === false;
        $this->RegisterVariableBoolean('VentPlanActive', 'Lüftungsplan aktiv', '~Switch', 53);
        $this->EnableAction('VentPlanActive');
        $this->RegisterVariableBoolean('HumAutoActive', 'Feuchte-Automatik aktiv', '~Switch', 54);
        $this->EnableAction('HumAutoActive');
        if ($newPlan) {
            $this->SetValue('VentPlanActive', true);
        }
        if ($newAlexa) {
            $this->SetValue('AlexaActive', $this->ReadPropertyBoolean('AlexaEnabled'));
        }
        if ($newClose) {
            $this->SetValue('CallCloseActive', $this->ReadPropertyBoolean('CallMayClose'));
        }
        $this->RegisterVariableBoolean('Nearby', 'Geofence: in der Nähe', '~Presence', 55);
        $this->RegisterVariableString('LastCaller', 'Letzter Anrufer', '', 60);
        $this->RegisterVariableString('EventLog', 'Ereignisprotokoll', '~HTMLBox', 70);
        $this->maskStoredNumbers();
        $this->renderLog();

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        // Bleibt das beim nächsten Start so stehen, wurde Symcon nicht ordentlich beendet
        $this->WriteAttributeBoolean('CleanStop', false);

        // Alte Protokolleinträge auch ohne neue Ereignisse löschen
        $this->cleanup();
        $this->SetTimerInterval('LogTimer', 3600000);
        $this->resumeTeach();
        $this->checkTargetNumbers();
        // Einmalig: Rufnummern ohne Bedingung als "unsicher" kennzeichnen
        // und die Lüftungszeit in Prozent umrechnen
        if (!$this->ReadAttributeBoolean('ConditionMigrated') || !$this->ReadAttributeBoolean('HumTimesMigrated') || $this->ReadPropertyInteger('VentPercent') <= 0) {
            $this->SetTimerInterval('PersistTimer', 1000);
        }

        // Nachrichten neu registrieren
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ($message !== IPS_KERNELSTARTED && $message !== IPS_KERNELSHUTDOWN) {
                    $this->UnregisterMessage($senderID, $message);
                }
            }
        }
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $parentID = $this->parentID();
        if ($parentID > 0) {
            $this->RegisterMessage($parentID, IM_CHANGESTATUS);
        }
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }

        $actorID = $this->ReadPropertyInteger('ActorID');
        $sensorID = $this->ReadPropertyInteger('SensorID');

        if ($actorID > 0 && IPS_InstanceExists($actorID)) {
            $this->RegisterReference($actorID);
        }
        if ($sensorID > 0 && IPS_VariableExists($sensorID)) {
            $this->RegisterReference($sensorID);
            $this->RegisterMessage($sensorID, VM_UPDATE);
        }
        $bottomID = $this->ReadPropertyInteger('SensorBottomID');
        if ($bottomID > 0 && $bottomID !== $sensorID && IPS_VariableExists($bottomID)) {
            $this->RegisterReference($bottomID);
            $this->RegisterMessage($bottomID, VM_UPDATE);
        }
        foreach ($this->watchedVariables() as $variableID) {
            $this->RegisterReference($variableID);
            $this->RegisterMessage($variableID, VM_UPDATE);
        }
        foreach ($this->getButtons() as $button) {
            $this->RegisterReference($button['VariableID']);
            $this->RegisterMessage($button['VariableID'], VM_UPDATE);
        }

        foreach (array_keys($this->getRemoteKeys()) as $variableID) {
            $this->RegisterReference($variableID);
            $this->RegisterMessage($variableID, VM_UPDATE);
        }

        if ($actorID <= 0 || !IPS_InstanceExists($actorID)) {
            $this->SetStatus(201);
            return;
        }
        if ($sensorID <= 0 || !IPS_VariableExists($sensorID)) {
            $this->SetStatus(202);
            return;
        }
        $this->SetStatus(102);

        if ($this->ReadPropertyBoolean('GeofenceEnabled')) {
            $this->registerHook($this->hookPath());
        }

        // Einmalig: frühere Alexa-Wiederholzeiten in die Überwachung übernehmen
        if (!$this->ReadAttributeBoolean('AlexaRepeatMigrated')) {
            $this->SetTimerInterval('PersistTimer', 1000);
        }

        // Nach dem Speichern gelernter Laufzeiten den Torzustand nicht neu ermitteln
        // Eine laufende Messung darf durch "Übernehmen" oder ein Neuladen nicht abbrechen
        $learning = $this->ReadAttributeString('LearnMode') !== '' && microtime(true) - $this->ReadAttributeFloat('LearnStart') < 130;
        if (!$skipInit && !$learning) {
            $this->initState();
            $this->resumeOpenTooLong();
        }
        $this->checkConnection();
        $this->SetBuffer('HumWindow', '');
        $this->checkHumTimes();
        $this->checkContacts();
        $this->updateVentTimers();
        $this->resumeVentClose();
        $this->updateTile();
    }

    public function GetConfigurationForm()
    {
        $form = file_get_contents(__DIR__ . '/form.json');
        $unsafe = $this->unsafeCallers();
        $unsafeText = 'UNSICHER: Diese Einträge öffnen allein über die Rufnummer, und Rufnummern lassen sich fälschen: ' . implode(', ', $unsafe) . '. Bitte eine Bedingung wählen und "Ohne Bedingung öffnen (unsicher)" ausschalten.';
        $form = str_replace(
            ['"%UNSAFE_VISIBLE%"', '"%TARGET_VISIBLE%"', '"%CALL_EXPANDED%"'],
            array_map(function (bool $on) {
                return $on ? 'true' : 'false';
            }, [count($unsafe) > 0, $this->targetMissing(), count($unsafe) > 0 || $this->targetMissing()]),
            $form
        );
        $texts = [
            '%HOOK%'    => $this->hookPath(),
            '%LEARNED%' => $this->learnedInfo(),
            '%UNSAFE%'  => $unsafeText,
            '%PIN%'     => $this->pinInfo(),
            '%TEACH%'   => $this->teachInfo(),
            '%POWER%'   => $this->powerInfo(),
            '%FORMKEY%' => $this->formKey(),
        ];
        return strtr($form, array_map(function ($text) {
            return substr(json_encode($text, JSON_UNESCAPED_SLASHES), 1, -1); // für JSON maskiert, ohne Anführungszeichen
        }, $texts));
    }

    public function GetConfigurationForParent()
    {
        $host = trim($this->ReadPropertyString('FritzHost'));
        return json_encode([
            'Host' => $host,
            'Port' => $this->ReadPropertyInteger('FritzPort'),
            'Open' => $host !== '',
        ]);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSHUTDOWN) {
            $this->WriteAttributeBoolean('CleanStop', true);
            return;
        }
        if ($Message === IPS_KERNELSTARTED) {
            $this->WriteAttributeFloat('KernelAt', microtime(true));
            if (!$this->ReadAttributeBoolean('CleanStop')) {
                $this->setPowerLock('Symcon wurde nicht ordentlich beendet (Stromausfall oder Absturz)');
            }
            if ($this->ReadAttributeInteger('PowerLock') !== self::POWER_OK && $this->ReadAttributeBoolean('PowerNotify')) {
                // Router und Internet sind nach einem Stromausfall oft erst nach Minuten wieder da
                $this->SetTimerInterval('PowerTimer', 300000);
            }
            if ($this->sequenceActive()) {
                // Timer überleben den Neustart nicht: angefangene Folge nicht irgendwann fortsetzen
                $this->abortSequence('Neustart von Symcon');
            }
            $this->ApplyChanges();
            return;
        }
        if ($Message === FM_CONNECT || $Message === FM_DISCONNECT) {
            $this->ApplyChanges();
            return;
        }
        if ($Message === IM_CHANGESTATUS) {
            $this->checkConnection();
            return;
        }
        if ($Message !== VM_UPDATE) {
            return;
        }
        if ($SenderID === $this->ReadPropertyInteger('SensorID')) {
            if ($Data[1]) { // nur bei Änderung
                $this->onSensor($this->sensorValueIsClosed($Data[0]));
            }
            return;
        }
        if ($SenderID === $this->ReadPropertyInteger('SensorBottomID')) {
            if ($Data[1]) {
                $this->SetTimerInterval('BottomTimer', self::BOTTOM_MS); // entprellen, danach auswerten
            }
            return;
        }
        if (in_array($SenderID, $this->watchedVariables(), true)) {
            $this->onWatched($SenderID, $Data[0], (bool) $Data[1]);
            return;
        }
        $remoteKeys = $this->getRemoteKeys();
        if (isset($remoteKeys[$SenderID])) {
            $this->onRemote($SenderID, $Data[0], $remoteKeys[$SenderID]);
            return; // nicht zusätzlich als Taster auswerten, sonst gäbe es zwei Impulse
        }
        $this->onButton($SenderID, $Data[0]);
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString);
        if (!isset($data->Buffer)) {
            return;
        }
        $buffer = $this->GetBuffer('Rx') . $data->Buffer;
        $lines = explode("\n", $buffer);
        $this->SetBuffer('Rx', (string) array_pop($lines));
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Format: Datum;RING;ConnectionID;Anrufer;Angerufene Nummer;Leitung;
            $fields = explode(';', $line);
            // Der Anrufmonitor meldet alle Gespräche im Haus: Rufnummern im Debug immer verdecken
            $this->SendDebug('Anrufmonitor', implode(';', array_merge(array_slice($fields, 0, 3), array_map(function ($field) {
                return preg_match_all('/\d/', $field) >= 4 ? $this->maskNumber($field) : $field;
            }, array_slice($fields, 3)))), 0);
            if (count($fields) >= 5 && $fields[1] === 'RING') {
                $this->HandleCall($fields[3], $fields[4]);
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if (!in_array($Ident, self::VISU_ACTIONS, true)) {
            if (!$this->formAllowed($Value)) {
                return;
            }
            $Value = $this->formValue($Value);
        }
        switch ($Ident) {
            case 'Control':
                if ($this->pinActive() && !in_array((int) $Value, [self::CMD_CLOSE, self::CMD_STOP], true)) {
                    $this->addLog('Visualisierung', $this->commandName((int) $Value) . ' abgelehnt: PIN erforderlich');
                    $this->tileNotice('PIN erforderlich');
                    break;
                }
                $this->runCommand((int) $Value, 'Visualisierung');
                break;
            case 'OpenPin':
                $this->openWithPin((string) $Value);
                break;
            case 'PowerReport':
                $this->setPowerLock('im Formular gemeldet');
                $this->formMessage($this->powerLocked() ? 'Die Lüftung ist gesperrt, bis das Tor einmal ganz auf und ganz zu gefahren ist.' : 'Der Schutz nach Stromausfall ist ausgeschaltet.');
                break;
            case 'PowerRelease':
                $this->clearPowerLock('Formular', 'Sperre nach Stromausfall von Hand aufgehoben');
                $this->formMessage('Die Sperre ist aufgehoben.');
                break;
            case 'PinSet':
                $this->setPin((string) $Value);
                break;
            case 'PinClear':
                $this->WriteAttributeString('PinHash', '');
                $this->WriteAttributeString('PinState', '{}');
                $this->addLog('Formular', 'PIN für die Visualisierung gelöscht');
                $this->UpdateFormField('PinInfo', 'caption', $this->pinInfo());
                $this->updateTile();
                $this->formMessage('PIN gelöscht. Das Tor lässt sich in der Visualisierung wieder ohne PIN öffnen.');
                break;
            case 'TeachStart':
                $this->startTeach();
                break;
            case 'TeachStop':
                $this->endTeach();
                break;
            case 'CallControl':
                $this->SetValue('CallControl', (bool) $Value);
                $this->addLog('Visualisierung', 'Anrufsteuerung ' . ($Value ? 'aktiviert' : 'gesperrt'));
                $this->updateTile();
                break;
            case 'HumAutoActive':
                $this->SetValue('HumAutoActive', (bool) $Value);
                $this->addLog('Visualisierung', 'Feuchte-Automatik ' . ($Value ? 'eingeschaltet' : 'ausgeschaltet'));
                $this->SetBuffer('HumWindow', '');
                $this->updateVentTimers();
                $this->updateTile();
                if ($Value && count($this->humAutoTimes()) === 0) {
                    $this->addLog('Feuchte-Automatik', 'Keine gültige Zeit eingetragen: Die Automatik startet nicht');
                    $this->tileNotice('Feuchte-Automatik: keine Zeiten eingetragen');
                }
                break;
            case 'VentPlanActive':
            case 'AlexaActive':
            case 'CallCloseActive':
                $this->SetValue($Ident, (bool) $Value);
                $names = ['AlexaActive' => 'Alexa-Ansagen ', 'CallCloseActive' => 'Schließen per Anruf ', 'VentPlanActive' => 'Lüftungsplan '];
                $this->addLog('Visualisierung', $names[$Ident] . ($Value ? 'eingeschaltet' : 'ausgeschaltet'));
                if ($Ident === 'AlexaActive' && !$Value) {
                    $this->SetTimerInterval('AlexaTimer', 0);
                }
                $this->updateTile();
                break;
            case 'SendNotification':
                $this->deliverNotification((string) $Value);
                break;
            case 'AlexaSay':
                $this->alexaDeliver((string) $Value);
                break;
            case 'AlexaTest':
                $this->alexaAnnounce($this->alexaText('AlexaTextOpen'), true);
                $this->formMessage('Testansage gesendet.');
                break;
            case 'LearnReset':
                $this->WriteAttributeInteger('LearnedOpen', 0);
                $this->WriteAttributeInteger('LearnedClose', 0);
                $this->WriteAttributeString('MarkUp', '[]');
                $this->WriteAttributeString('MarkDown', '[]');
                $this->UpdateFormField('LearnedInfo', 'caption', $this->learnedInfo());
                $this->addLog('Einlernen', 'Gelernte Laufzeiten gelöscht, es gelten die Werte aus dem Formular');
                $this->formMessage('Gelernte Laufzeiten gelöscht.');
                break;
            case 'LearnClose':
                $this->learnCloseStart();
                break;
            case 'LearnOpenStart':
                $this->learnOpenStart();
                break;
            case 'LearnStop':
            case 'LearnCloseStop':
                $mode = $this->ReadAttributeString('LearnMode');
                if ($mode === 'close') {
                    $this->learnCloseStop();
                } elseif ($mode === 'open') {
                    $this->learnOpenStop();
                } else {
                    $this->formMessage('Es läuft keine Messung. Bitte zuerst "Laufzeit Zu messen" oder "Laufzeit Auf messen" starten.');
                }
                break;
            case 'LearnOpenStop':
                $this->learnOpenStop();
                break;
            case 'TestImpulse':
                $this->runCommand(self::CMD_IMPULSE, 'Test');
                break;
            case 'TestCall':
                $this->HandleCall((string) $Value, '');
                // Kann im Anlernmodus eine volle Rufnummer enthalten, daher nicht in den Debug
                $this->formMessage('Testanruf ausgewertet: ' . $this->GetValue('LastCaller'), false);
                break;
            case 'ClearLog':
                $this->WriteAttributeString('Log', '[]');
                $this->renderLog();
                break;
            case 'SetState':
                // Manuelle Korrektur aus dem Formular
                $this->cancelSequence();
                $this->applyState((int) $Value, in_array((int) $Value, [self::ST_OPEN, self::ST_STOPPED, self::ST_VENT, self::ST_OPENING], true) ? 1 : -1);
                $this->addLog('Formular', 'Status manuell gesetzt: ' . self::STATE_NAMES[(int) $Value]);
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    /**
     * Ereignisse der internen Timer. Eigene Funktion statt RequestAction, damit nur Symcon selbst sie auslöst.
     * Nicht für eigene Skripte gedacht.
     */
    public function TimerEvent(string $Name): void
    {
        switch ($Name) {
            case 'TeachTimer':
                $this->endTeach();
                break;
            case 'SequenceTimer':
                $this->processSequence();
                break;
            case 'MotionTimer':
                $this->onMotionTimer();
                break;
            case 'ConfirmTimer':
                $this->onConfirmTimer();
                break;
            case 'PositionTimer':
                $this->SetValue('Position', (int) round($this->currentPosition()));
                $this->updateTile();
                break;
            case 'OpenTooLongTimer':
                $this->onOpenTooLongTimer();
                break;
            case 'ImpulseOffTimer':
                $this->SetTimerInterval('ImpulseOffTimer', 0);
                @HM_WriteValueBoolean($this->ReadPropertyInteger('ActorID'), 'STATE', false);
                break;
            case 'ReconnectTimer':
                $this->reconnect();
                break;
            case 'NearbyTimer':
                $this->SetTimerInterval('NearbyTimer', 0);
                $this->SetValue('Nearby', false);
                $this->addLog('Geofence', 'In der Nähe nach Zeitablauf zurückgesetzt');
                $this->updateTile();
                break;
            case 'PersistTimer':
                $this->persistLearnedRuntimes();
                break;
            case 'AlexaTimer':
                $this->onAlexaTimer();
                break;
            case 'SafetyTimer':
                $this->onSafetyTimer();
                break;
            case 'ScheduleTimer':
                $this->onScheduleTimer();
                break;
            case 'VentCloseTimer':
                $this->onVentCloseTimer();
                break;
            case 'HumAutoTimer':
                $this->onHumAutoTimer();
                break;
            case 'LogTimer':
                $this->cleanup();
                break;
            case 'SettleTimer':
                $this->onSettleTimer();
                break;
            case 'BottomTimer':
                $this->onBottomTimer();
                break;
            case 'PowerTimer':
                $this->onPowerTimer();
                break;
            default:
                throw new Exception('Ungültiger Timer: ' . $Name);
        }
    }

    // ------------------------------------------------------------------
    // Öffentliche Befehle (GAR_Open, GAR_Close, ...)
    // ------------------------------------------------------------------

    public function Open(): void
    {
        $this->runCommand(self::CMD_OPEN, 'Skript');
    }

    public function Close(): void
    {
        $this->runCommand(self::CMD_CLOSE, 'Skript');
    }

    public function Stop(): void
    {
        $this->runCommand(self::CMD_STOP, 'Skript');
    }

    public function Ventilate(): void
    {
        $this->runCommand(self::CMD_VENT, 'Skript');
    }

    public function Toggle(): void
    {
        $this->runCommand(self::CMD_TOGGLE, 'Skript');
    }

    public function Impulse(): void
    {
        $this->runCommand(self::CMD_IMPULSE, 'Skript');
    }

    public function GetState(): int
    {
        return $this->state();
    }

    /**
     * Wertet einen eingehenden Anruf aus. Wird vom FRITZ!Box-Anrufmonitor aufgerufen,
     * kann aber auch aus eigenen Skripten genutzt werden (z. B. andere Telefonanlage).
     */
    public function HandleCall(string $Caller, string $Called): void
    {
        $callerNorm = $this->normalizeNumber($Caller);
        $calledNorm = $this->normalizeNumber($Called);
        $this->SendDebug('Anruf', 'Anrufer=' . $this->maskNumber($callerNorm) . ' Ziel=' . $this->maskNumber($calledNorm), 0);

        // Nur Anrufe auf die Garagen-Rufnummer(n)
        $targets = $this->targetNumbers();
        if (count($targets) > 0 && $Called !== '') {
            $hit = false;
            foreach ($targets as $target) {
                if ($this->numberEndsWith($calledNorm, $this->normalizeNumber($target))) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                $this->SendDebug('Anruf', 'Nicht an die Garagen-Rufnummer, ignoriert', 0);
                return;
            }
        }

        if ($callerNorm === '') {
            $this->rejectCall('unbekannt', 'Rufnummer unterdrückt');
            return;
        }

        $entry = null;
        foreach (json_decode($this->ReadPropertyString('Whitelist'), true) ?: [] as $row) {
            if ($this->normalizeNumber((string) ($row['Number'] ?? '')) === $callerNorm) {
                $entry = $row;
                break;
            }
        }
        // Bekannte Personen nur mit Namen, fremde Nummern nur mit den letzten 3 Ziffern
        $label = trim((string) ($entry['Name'] ?? ''));
        if ($label === '') {
            $label = $this->maskNumber($callerNorm);
        }
        if ($entry === null && $this->teachActive()) {
            $this->teachCaller($callerNorm);
        }

        if (!$this->GetValue('CallControl')) {
            $this->rejectCall($label, 'Anrufsteuerung gesperrt');
            return;
        }
        if ($entry === null) {
            $this->rejectCall($label, 'Nummer nicht freigegeben');
            return;
        }
        if (empty($entry['Active'])) {
            $this->rejectCall($label, 'Nummer deaktiviert');
            return;
        }
        if (!$this->inTimeWindow((string) ($entry['From'] ?? ''), (string) ($entry['To'] ?? ''))) {
            $this->rejectCall($label, 'außerhalb des Zeitfensters');
            return;
        }

        // Zweiter Faktor: frei wählbare Bedingungsvariable (z. B. Geofence "in der Nähe")
        $conditionID = (int) ($entry['ConditionID'] ?? 0);
        if ($conditionID > 0) {
            if (!IPS_VariableExists($conditionID) || !GetValue($conditionID)) {
                $reason = IPS_VariableExists($conditionID) ? 'zweiter Faktor nicht erfüllt (' . IPS_GetName($conditionID) . ')' : 'Bedingungsvariable fehlt';
                $this->rejectCall($label, $reason, false);
                $this->notify('Garage: Anruf blockiert', 'Anruf von ' . $label . ' nicht ausgeführt: ' . $reason . '. Falls du das nicht warst, könnte die Rufnummer gefälscht sein.', 'NotifySecondFactor', 1);
                return;
            }
        } elseif (!$this->mayOpenWithoutCondition($entry)) {
            $this->rejectCall($label, 'keine Bedingung eingetragen');
            return;
        }

        if ($this->commandLocked() && !$this->ventStarting()) {
            $this->endVentClose(); // auch ein ignorierter Anruf ist eine Bedienung: nicht mehr von selbst schließen
            $this->rejectCall($label, 'Tor wurde gerade erst bedient', false);
            return;
        }

        // Rate-Limit
        $now = time();
        $history = array_values(array_filter(json_decode($this->ReadAttributeString('CallHistory'), true) ?: [], function ($t) use ($now) {
            return $now - $t < 3600;
        }));
        $minInterval = $this->ReadPropertyInteger('CallMinInterval');
        if (count($history) > 0 && $now - max($history) < $minInterval) {
            $this->rejectCall($label, 'Wiederholung innerhalb von ' . $minInterval . ' s', false);
            return;
        }
        $maxPerHour = $this->ReadPropertyInteger('CallMaxPerHour');
        if ($maxPerHour > 0 && count($history) >= $maxPerHour) {
            $this->SetValue('CallControl', false);
            $this->rejectCall($label, 'Rate-Limit erreicht, Anrufsteuerung gesperrt', false);
            $this->notify('Garage: Anrufsteuerung gesperrt', 'Mehr als ' . $maxPerHour . ' Öffnungen per Anruf in einer Stunde. Letzter Anruf: ' . $label . '. Bitte in der Visualisierung wieder freigeben.', 'NotifyRateLimit', 1);
            return;
        }

        $state = $this->state();
        // Optional: Anruf darf auch schließen (global eingeschaltet UND für diese Nummer erlaubt)
        $mayClose = (bool) $this->GetValue('CallCloseActive') && !empty($entry['MayClose']);
        if ($mayClose && in_array($state, [self::ST_OPEN, self::ST_VENT, self::ST_STOPPED], true)) {
            $history[] = $now;
            $this->WriteAttributeString('CallHistory', json_encode($history));
            $this->setLastCaller($label, 'geschlossen');
            $this->runCommand(self::CMD_CLOSE, 'Anruf ' . $label);
            $this->notify('Garage wird geschlossen', 'Tor per Anruf von ' . $label . ' geschlossen (aus ' . self::STATE_NAMES[$state] . ').', 'NotifyCallOpen', 1);
            return;
        }
        if (($state === self::ST_OPEN || $state === self::ST_OPENING) && !$this->ventStarting()) {
            $this->setLastCaller($label, 'Tor bereits offen');
            $this->addLog('Anruf', $label . ': Tor ist bereits offen');
            $this->notify('Garage', 'Anruf von ' . $label . ': Tor ist bereits offen.', 'NotifyCallOpen');
            return;
        }
        if ($state === self::ST_UNKNOWN || $state === self::ST_FAULT) {
            $this->rejectCall($label, 'Torstatus ' . self::STATE_NAMES[$state] . ', bitte vor Ort bedienen', false);
            $this->notify('Garage: nicht geöffnet', 'Anruf von ' . $label . ' erkannt, aber der Torstatus ist ' . self::STATE_NAMES[$state] . '. Bitte das Tor einmal über den Taster schließen.', 'NotifyFault', 1);
            return;
        }

        $history[] = $now;
        $this->WriteAttributeString('CallHistory', json_encode($history));
        $this->setLastCaller($label, 'geöffnet');
        $this->runCommand(self::CMD_OPEN, 'Anruf ' . $label);
        $this->notify('Garage geöffnet', 'Tor per Anruf von ' . $label . ' geöffnet.', 'NotifyCallOpen');
    }

    // ------------------------------------------------------------------
    // Befehlsplanung
    // ------------------------------------------------------------------

    /**
     * Führt einen Befehl aus. Jede Torbewegung läuft hierüber, Prüfung und erster Impuls unter derselben
     * Sperre. $press = Tastendruck, der eine laufende Folge abbricht. $ventMinutes = Dauer einer
     * Plan-/Automatik-Lüftung. Liefert true, wenn der Befehl angenommen wurde und das Tor sich bewegt.
     */
    private function runCommand(int $command, string $source, bool $press = false, int $ventMinutes = 0): bool
    {
        if (!$this->lock()) {
            $this->addLog($source, 'Befehl verworfen, Modul beschäftigt');
            return false;
        }
        try {
            $auto = in_array($source, self::AUTO_SOURCES, true);
            if (!$auto) {
                // Jemand bedient das Tor (auch wenn der Befehl gleich ignoriert wird): geplantes Schließen verwerfen
                $this->endVentClose();
            }
            if (!$auto && $this->ventStarting() && ($command === self::CMD_OPEN
                || (in_array($command, [self::CMD_TOGGLE, self::CMD_IMPULSE], true) && $this->ReadAttributeBoolean('CommandAuto') && $this->commandLocked(true)))) {
                // Tor fährt gerade in die Lüftung und soll auf: ohne Impuls weiterfahren lassen
                $this->cancelSequence();
                $this->WriteAttributeInteger('SeqGoal', self::CMD_OPEN);
                $this->WriteAttributeFloat('CommandAt', microtime(true));
                $this->WriteAttributeBoolean('CommandAuto', false);
                $this->addLog($source, 'Öffnen: Lüftung abgebrochen, Tor fährt weiter ganz auf');
                return true;
            }
            if ($auto) {
                $blocked = $command === self::CMD_VENT ? $this->autoVentBlocked() : $this->autoCloseBlocked();
                if ($blocked !== null) {
                    $this->addLog($source, $this->commandName($command) . ' nicht gestartet: ' . $blocked);
                    return false;
                }
            }
            if ($command !== self::CMD_STOP && $this->commandLocked($auto)) {
                $this->addLog($source, $this->commandName($command) . ' ignoriert: Tor wurde gerade erst bedient (Sperre gegen Doppelauslösung)');
                if ($source === 'Visualisierung') {
                    $this->tileNotice('Bitte kurz warten');
                }
                return false;
            }
            if ($press && $this->sequenceActive()) {
                // Tastendruck während einer laufenden Sequenz bricht ab und stoppt
                if ($command === self::CMD_VENT) {
                    $this->addLog($source, 'Lüftung nicht gestartet: Tor wird gerade bewegt');
                    return false;
                }
                $this->cancelSequence();
                $this->addLog($source, 'Sequenz durch Tastendruck abgebrochen');
                if (!in_array($this->state(), [self::ST_OPENING, self::ST_CLOSING], true)) {
                    return false;
                }
                $command = self::CMD_STOP;
            }
            $this->WriteAttributeString('LearnMode', '');
            $steps = $this->plan($command, $source);
            if ($steps === null) {
                return false; // nichts zu tun, bereits protokolliert
            }
            $this->cancelSequence();
            if ($command !== self::CMD_STOP) {
                $this->WriteAttributeFloat('CommandAt', microtime(true));
                $this->WriteAttributeBoolean('CommandAuto', $auto);
            }
            // Läuft der letzte Impuls noch, käme ein weiterer am Antrieb nicht als eigener Impuls an
            $rest = $this->impulseRestMs();
            if ($rest > 0) {
                array_unshift($steps, ['t' => 'wait', 'ms' => $rest]);
            }
            $this->addLog($source, $this->commandName($command) . ' (aus ' . self::STATE_NAMES[$this->state()] . ', ' . $this->countImpulses($steps) . ' Impuls(e))');
            $this->WriteAttributeInteger('SeqGoal', $command);
            $this->WriteAttributeString('Sequence', json_encode($steps));
            if ($auto && $command === self::CMD_VENT) {
                // Schließtermin nur zusammen mit einem wirklich angenommenen Start setzen
                $this->WriteAttributeFloat('PlanVentStart', microtime(true));
                $this->WriteAttributeBoolean('VentByAuto', $source === 'Feuchte-Automatik');
                $this->WriteAttributeBoolean('VentCloseWarned', false);
                $this->WriteAttributeFloat('VentCloseAt', microtime(true) + $ventMinutes * 60);
                $this->SetTimerInterval('VentCloseTimer', $ventMinutes * 60000);
            } elseif ($auto) {
                $this->endVentClose();
            }
            return $this->runSequence();
        } finally {
            $this->unlock();
        }
    }

    /** Das Tor fährt gerade in die Lüftungsposition, der Stopp-Impuls kommt erst noch. */
    private function ventStarting(): bool
    {
        return $this->sequenceActive() && $this->ReadAttributeInteger('SeqGoal') === self::CMD_VENT && $this->state() === self::ST_OPENING;
    }

    /** Grund, warum Wochenplan und Feuchte-Automatik jetzt nicht starten dürfen, oder null. Im Zweifel kein Start. */
    private function autoVentBlocked(): ?string
    {
        if ($this->state() !== self::ST_CLOSED) {
            return 'Tor ist ' . self::STATE_NAMES[$this->state()];
        }
        if ($this->bottomClosed() === false || !$this->sensorClosed()) {
            return 'Tor ist laut Kontakt nicht zu';
        }
        if ($this->sequenceActive() || $this->ReadAttributeString('LearnMode') !== '') {
            return 'Tor wird gerade bedient';
        }
        if ($this->powerLocked()) {
            return $this->powerText();
        }
        $fault = $this->contactFault();
        if ($fault !== '') {
            return $fault;
        }
        // Nach Neustart oder "Übernehmen" gilt das Tor bei Kontakt "zu" als geschlossen, obwohl es
        // gerade anfahren könnte. Deshalb muss es erst eine Weile unverändert zu sein.
        $closedFor = microtime(true) - $this->ReadAttributeFloat('MotionStart');
        if ($closedFor < self::AUTO_REST) {
            return 'Tor ist noch keine ' . self::AUTO_REST . ' Sekunden zu';
        }
        return null;
    }

    /** Letzte Prüfung direkt vor dem automatischen Schließ-Impuls. */
    private function autoCloseBlocked(): ?string
    {
        if ($this->state() !== self::ST_VENT || $this->ReadAttributeFloat('VentCloseAt') <= 0 || $this->sequenceActive()) {
            return 'Tor wurde inzwischen bedient';
        }
        return $this->ventCloseBlocked();
    }

    /**
     * Gemeinsame Sperre gegen Doppelauslösung: Hat gerade erst jemand das Tor bewegt, egal auf welchem Weg?
     * Ein Start durch Plan oder Automatik sperrt nur andere automatische Befehle, nie die Bedienung von Hand.
     */
    private function commandLocked(bool $auto = false): bool
    {
        $elapsed = microtime(true) - $this->ReadAttributeFloat('CommandAt');
        // negativ nur, wenn die Uhr zurückgestellt wurde
        return $elapsed >= 0 && $elapsed < self::COMMAND_LOCK && ($auto || !$this->ReadAttributeBoolean('CommandAuto'));
    }

    /** Millisekunden, bis der letzte Impuls sicher vorbei ist (0 = sofort möglich). */
    private function impulseRestMs(): int
    {
        $elapsed = (microtime(true) - $this->ReadAttributeFloat('LastImpulse')) * 1000;
        $need = max(100, $this->ReadPropertyInteger('ImpulseMs')) + self::IMPULSE_GAP_MS;
        return $elapsed >= 0 && $elapsed < $need ? (int) ceil($need - $elapsed) : 0;
    }

    /**
     * Liefert die Schrittfolge für einen Befehl oder null, wenn nichts zu tun ist.
     */
    private function plan(int $command, string $source): ?array
    {
        $state = $this->state();
        $dir = $this->ReadAttributeInteger('Direction');
        $mode = $this->ReadPropertyInteger('DriveMode');
        $pause = ['t' => 'wait', 'ms' => $this->ReadPropertyInteger('PauseMs')];
        $imp = ['t' => 'imp'];
        $unsafe = ($state === self::ST_UNKNOWN || $state === self::ST_FAULT);

        if ($command === self::CMD_TOGGLE) {
            switch ($state) {
                case self::ST_CLOSED:
                    $command = self::CMD_OPEN;
                    break;
                case self::ST_OPENING:
                case self::ST_CLOSING:
                    $command = ($mode === self::MODE_OPEN_CLOSE) ? self::CMD_IMPULSE : self::CMD_STOP;
                    break;
                default:
                    $command = self::CMD_CLOSE;
            }
        }

        switch ($command) {
            case self::CMD_IMPULSE:
                return [$imp];

            case self::CMD_OPEN:
                if ($unsafe) {
                    return array_merge($this->referenceSteps(), [$pause, $imp]);
                }
                switch ($state) {
                    case self::ST_CLOSED:
                        return [$imp];
                    case self::ST_OPENING:
                    case self::ST_OPEN:
                        $this->addLog($source, 'Öffnen: Tor ist bereits ' . self::STATE_NAMES[$state]);
                        return null;
                    case self::ST_CLOSING:
                        return ($mode === self::MODE_OPEN_CLOSE) ? [$imp] : [$imp, $pause, $imp];
                    case self::ST_STOPPED:
                    case self::ST_VENT:
                        if ($state === self::ST_STOPPED && $dir < 0) {
                            return [$imp];
                        }
                        return ($mode === self::MODE_OPEN_CLOSE) ? [$imp] : [$imp, $pause, $imp, $pause, $imp];
                }
                return null;

            case self::CMD_CLOSE:
                if ($unsafe) {
                    return $this->referenceSteps();
                }
                switch ($state) {
                    case self::ST_CLOSED:
                    case self::ST_CLOSING:
                        $this->addLog($source, 'Schließen: Tor ist bereits ' . self::STATE_NAMES[$state]);
                        return null;
                    case self::ST_OPEN:
                    case self::ST_VENT:
                        return [$imp];
                    case self::ST_OPENING:
                        return ($mode === self::MODE_OPEN_CLOSE) ? [$imp] : [$imp, $pause, $imp];
                    case self::ST_STOPPED:
                        if ($dir > 0) {
                            return [$imp];
                        }
                        return ($mode === self::MODE_OPEN_CLOSE) ? [$imp] : [$imp, $pause, $imp, $pause, $imp];
                }
                return null;

            case self::CMD_STOP:
                if ($this->sequenceActive()) {
                    $this->cancelSequence();
                    $this->addLog($source, 'Laufende Sequenz abgebrochen');
                }
                if ($mode === self::MODE_OPEN_CLOSE) {
                    $this->addLog($source, 'Stopp ist mit der eingestellten Impulsfolge (Auf-Zu) nicht möglich');
                    return null;
                }
                if ($state === self::ST_OPENING || $state === self::ST_CLOSING) {
                    return [['t' => 'imp', 'stop' => true]];
                }
                $this->addLog($source, 'Stopp: Tor fährt nicht');
                return null;

            case self::CMD_VENT:
                if ($this->powerLocked()) {
                    $this->addLog($source, 'Lüftung nicht gestartet: ' . $this->powerText());
                    if ($source === 'Visualisierung') {
                        $this->tileNotice('Lüftung gesperrt. ' . $this->powerText());
                    }
                    return null;
                }
                if ($mode === self::MODE_OPEN_CLOSE) {
                    $this->addLog($source, 'Lüftung braucht die Impulsfolge Auf-Stopp-Zu-Stopp');
                    return null;
                }
                if ($state === self::ST_VENT) {
                    $this->addLog($source, 'Lüftung: Tor steht bereits in Lüftungsposition');
                    return null;
                }
                // Lüftung startet auf allen Wegen nur aus geschlossenem Tor
                if ($state !== self::ST_CLOSED || $this->bottomClosed() === false) {
                    $this->addLog($source, 'Lüftung nicht gestartet: Tor ist ' . ($state === self::ST_CLOSED ? 'nicht ganz zu' : self::STATE_NAMES[$state]));
                    if ($source === 'Visualisierung') {
                        $this->tileNotice('Lüftung geht nur, wenn das Tor zu ist');
                    }
                    return null;
                }
                return [
                    $imp,
                    ['t' => 'wait', 'ms' => max(100, $this->ventMs() + $this->ReadPropertyInteger('LatencyMs'))],
                    ['t' => 'vent'],
                ];
        }
        return null;
    }

    /**
     * Referenzfahrt bei unbekanntem Zustand: Impuls, auf "zu" warten, ggf. wiederholen.
     * Bei Auf-Stopp-Zu-Stopp ist das Tor nach spätestens 4 Impulsen geschlossen.
     */
    private function referenceSteps(): array
    {
        if ($this->closedConfirmed()) {
            return [];
        }
        $timeout = max($this->runtimeOpen(), $this->runtimeClose()) + $this->ReadPropertyInteger('ToleranceMs');
        $steps = [];
        for ($i = 1; $i <= 4; $i++) {
            $steps[] = ['t' => 'imp', 'ref' => true];
            $steps[] = ['t' => 'closed', 'ms' => $timeout, 'soft' => $i < 4, 'ref' => true];
        }
        return $steps;
    }

    // ------------------------------------------------------------------
    // Sequenzausführung
    // ------------------------------------------------------------------

    private function processSequence(): void
    {
        if (!$this->lock()) {
            $this->SetTimerInterval('SequenceTimer', 200);
            return;
        }
        try {
            $this->runSequence();
        } finally {
            $this->unlock();
        }
    }

    /** Arbeitet die Schrittfolge ab, nur unter lock() aufrufen. Liefert false, wenn abgebrochen wurde. */
    private function runSequence(): bool
    {
        $this->SetTimerInterval('SequenceTimer', 0);
        // Ein überholter Timer darf die Pause einer neuen Folge nicht abkürzen
        $due = $this->ReadAttributeFloat('SeqDue');
        if ($due > 0) {
            $left = (int) ceil(($due - microtime(true)) * 1000);
            if ($left > 30 && $left <= $this->ReadAttributeInteger('SeqWaitMs')) {
                $this->SetTimerInterval('SequenceTimer', $left);
                return true;
            }
            $this->WriteAttributeFloat('SeqDue', 0.0);
        }
        $steps = json_decode($this->ReadAttributeString('Sequence'), true) ?: [];
        while (count($steps) > 0) {
            $step = $steps[0];
            switch ($step['t']) {
                case 'imp':
                case 'vent':
                    if ($step['t'] === 'imp' && $this->ReadAttributeInteger('SeqGoal') === self::CMD_OPEN
                        && $this->state() === self::ST_CLOSING && $this->bottomClosed() === true) {
                        // Öffnen aus niedriger Lüftung: Tor ist schon unten, ab hier genügt ein Impuls
                        $this->applyState(self::ST_CLOSED, -1, null, true);
                        $steps = [['t' => 'wait', 'ms' => $this->ReadPropertyInteger('PauseMs')], ['t' => 'imp']];
                        break;
                    }
                    array_shift($steps);
                    if (!empty($step['stop']) && !in_array($this->state(), [self::ST_OPENING, self::ST_CLOSING], true)) {
                        break; // Tor ist inzwischen angekommen, ein Impuls würde es wieder anfahren
                    }
                    if (!$this->sendImpulse()) {
                        $this->abortSequence($this->GetBuffer('ImpulseError'), true);
                        return false;
                    }
                    if ($step['t'] === 'vent') {
                        $this->applyState(self::ST_VENT, 1);
                        $this->addLog('Modul', 'Lüftungsposition erreicht');
                    }
                    break;

                case 'wait':
                    array_shift($steps);
                    $this->WriteAttributeString('Sequence', json_encode($steps));
                    $ms = max(1, (int) $step['ms']);
                    $this->WriteAttributeInteger('SeqWaitMs', $ms);
                    $this->WriteAttributeFloat('SeqDue', microtime(true) + $ms / 1000);
                    $this->SetTimerInterval('SequenceTimer', $ms);
                    return true;

                case 'closed':
                    if ($this->state() === self::ST_CLOSED) {
                        array_shift($steps);
                        $this->WriteAttributeFloat('SeqDeadline', 0.0);
                        if (!empty($step['ref'])) {
                            $steps = array_values(array_filter($steps, function ($s) {
                                return empty($s['ref']);
                            }));
                        }
                        break;
                    }
                    $deadline = $this->ReadAttributeFloat('SeqDeadline');
                    if ($deadline <= 0) {
                        $deadline = microtime(true) + $step['ms'] / 1000;
                        $this->WriteAttributeFloat('SeqDeadline', $deadline);
                    }
                    if (microtime(true) < $deadline) {
                        $this->WriteAttributeString('Sequence', json_encode($steps));
                        $this->SetTimerInterval('SequenceTimer', 500);
                        return true;
                    }
                    $this->WriteAttributeFloat('SeqDeadline', 0.0);
                    if (!empty($step['soft'])) {
                        array_shift($steps);
                        break;
                    }
                    $this->abortSequence('Tor wurde nicht geschlossen');
                    $this->applyState(self::ST_FAULT, $this->ReadAttributeInteger('Direction'));
                    $this->notify('Garage: Störung', 'Das Tor hat die Endlage "zu" nicht erreicht. Bitte vor Ort prüfen.', 'NotifyFault', 1);
                    return false;

                default:
                    array_shift($steps);
            }
        }
        $this->WriteAttributeString('Sequence', '[]');
        return true;
    }

    private function sequenceActive(): bool
    {
        return $this->ReadAttributeString('Sequence') !== '[]';
    }

    private function cancelSequence(): void
    {
        $this->SetTimerInterval('SequenceTimer', 0);
        $this->WriteAttributeString('Sequence', '[]');
        $this->WriteAttributeFloat('SeqDeadline', 0.0);
        $this->WriteAttributeFloat('SeqDue', 0.0);
    }

    private function abortSequence(string $reason, bool $actorProblem = false): void
    {
        $this->cancelSequence();
        $this->endVentClose();
        $this->addLog('Modul', 'Sequenz abgebrochen: ' . $reason);
        if ($actorProblem) {
            $this->notify('Garage: Störung', 'Kein Impuls gesendet: ' . $reason . '. Das Tor wurde nicht bewegt.', 'NotifyFault', 1);
        }
    }

    /** Liefert einen Grund, warum gerade kein Impuls gesendet werden darf, sonst null. */
    private function actorBlocked(): ?string
    {
        $unreachID = $this->ReadPropertyInteger('UnreachID');
        if ($unreachID > 0 && IPS_VariableExists($unreachID) && GetValue($unreachID)) {
            return 'Aktor laut Zentrale nicht erreichbar (UNREACH)';
        }
        $dutyID = $this->ReadPropertyInteger('DutyCycleID');
        if ($dutyID > 0 && IPS_VariableExists($dutyID)) {
            $duty = (float) GetValue($dutyID);
            if ($duty >= $this->ReadPropertyInteger('DutyCycleMax')) {
                return 'Duty Cycle zu hoch (' . round($duty) . ' %)';
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Impuls und Zustandsautomat
    // ------------------------------------------------------------------

    private function sendImpulse(): bool
    {
        $actorID = $this->ReadPropertyInteger('ActorID');
        $ms = max(100, $this->ReadPropertyInteger('ImpulseMs'));

        $blocked = $this->actorBlocked();
        if ($blocked !== null) {
            $this->SetBuffer('ImpulseError', $blocked);
            $this->LogMessage('Impuls nicht gesendet: ' . $blocked, KL_WARNING);
            return false;
        }
        $this->SetBuffer('ImpulseError', 'Aktor nicht erreichbar');

        if ($this->ReadPropertyInteger('ImpulseMethod') === self::IMPULSE_ON_TIME) {
            $ok = @HM_WriteValueFloat($actorID, 'ON_TIME', $ms / 1000);
            $ok = $ok && @HM_WriteValueBoolean($actorID, 'STATE', true);
        } else {
            $ok = @HM_WriteValueBoolean($actorID, 'STATE', true);
            if ($ok) {
                $this->SetTimerInterval('ImpulseOffTimer', $ms);
            }
        }
        if (!$ok) {
            $this->LogMessage('Impuls an Aktor ' . $actorID . ' fehlgeschlagen', KL_ERROR);
            return false;
        }

        $this->WriteAttributeFloat('LastImpulse', microtime(true));
        [$newState, $newDir] = $this->predict($this->state(), $this->ReadAttributeInteger('Direction'));
        // Volle Fahrt aus einer Endlage: Zeit bis zur Sensormarke mitmessen
        $run = '';
        if ($this->state() === self::ST_CLOSED && $newState === self::ST_OPENING) {
            $run = 'up';
        } elseif ($this->state() === self::ST_OPEN && $newState === self::ST_CLOSING) {
            $run = 'down';
        }
        $this->startMark($run, false);
        // Stand das Tor unter der Marke, kann es unbemerkt schon zu gewesen sein. Dann öffnet dieser Impuls.
        $this->WriteAttributeFloat('LowCloseAt', $newState === self::ST_CLOSING && $this->sensorClosed() ? microtime(true) : 0.0);
        $this->SendDebug('Impuls', self::STATE_NAMES[$this->state()] . ' -> ' . self::STATE_NAMES[$newState], 0);
        $this->addLog('Aktor', 'Impuls gesendet (' . self::STATE_NAMES[$this->state()] . ' -> ' . self::STATE_NAMES[$newState] . ')');
        $this->applyState($newState, $newDir);
        return true;
    }

    /**
     * Was macht der Antrieb beim nächsten Impuls? Liefert [Zustand, Richtung].
     */
    private function predict(int $state, int $dir): array
    {
        if ($state === self::ST_UNKNOWN || $state === self::ST_FAULT) {
            return [self::ST_UNKNOWN, $dir];
        }
        if ($this->ReadPropertyInteger('DriveMode') === self::MODE_OPEN_CLOSE) {
            switch ($state) {
                case self::ST_CLOSED:
                    return [self::ST_OPENING, 1];
                case self::ST_OPENING:
                case self::ST_OPEN:
                case self::ST_VENT:
                    return [self::ST_CLOSING, -1];
                case self::ST_CLOSING:
                    return [self::ST_OPENING, 1];
                default:
                    return $dir > 0 ? [self::ST_CLOSING, -1] : [self::ST_OPENING, 1];
            }
        }
        switch ($state) {
            case self::ST_CLOSED:
                return [self::ST_OPENING, 1];
            case self::ST_OPENING:
                return [self::ST_STOPPED, 1];
            case self::ST_OPEN:
            case self::ST_VENT:
                return [self::ST_CLOSING, -1];
            case self::ST_CLOSING:
                return [self::ST_STOPPED, -1];
            case self::ST_STOPPED:
            default:
                return $dir > 0 ? [self::ST_CLOSING, -1] : [self::ST_OPENING, 1];
        }
    }

    private function applyState(int $newState, int $newDir, ?float $forcePosition = null, bool $silent = false): void
    {
        $oldState = $this->state();
        $position = $forcePosition ?? $this->currentPosition();
        $now = microtime(true);
        $learning = $this->ReadAttributeString('LearnMode') !== '';

        if ($newState === self::ST_CLOSED) {
            $position = 0.0;
        } elseif ($newState === self::ST_OPEN) {
            $position = 100.0;
        }

        $this->WriteAttributeFloat('PositionStart', $position);
        $this->WriteAttributeFloat('MotionStart', $now);
        if (in_array($newState, [self::ST_VENT, self::ST_STOPPED, self::ST_OPEN], true)) {
            $this->WriteAttributeBoolean('StandContact', $this->sensorClosed());
        }
        $this->WriteAttributeInteger('Direction', $newDir);
        $this->SetValue('Status', $newState);
        $this->SetValue('Position', (int) round($position));
        $this->SetValue('StateSafe', !in_array($newState, [self::ST_UNKNOWN, self::ST_FAULT], true));

        // Fahrtüberwachung
        $this->SetTimerInterval('MotionTimer', 0);
        $this->SetTimerInterval('PositionTimer', 0);
        $this->SetTimerInterval('SettleTimer', 0);
        $this->SetBuffer('Settling', '');
        $this->SetTimerInterval('ConfirmTimer', 0);
        if ($newState === self::ST_OPENING) {
            $ms = $learning ? 120000 : (int) max(1000, (100 - $position) / 100 * $this->runtimeOpen());
            $this->SetTimerInterval('MotionTimer', $ms);
            $this->SetTimerInterval('PositionTimer', 1000);
            if ($this->sensorClosed()) {
                $this->SetTimerInterval('ConfirmTimer', $this->confirmMs());
            }
        } elseif ($newState === self::ST_CLOSING) {
            $ms = $learning ? 120000 : (int) max(500, $position / 100 * $this->runtimeClose());
            $this->SetTimerInterval('MotionTimer', $ms);
            $this->SetTimerInterval('PositionTimer', 1000);
        }

        $this->SetTimerInterval('SafetyTimer', 0);
        $this->SetBuffer('LateClose', '');

        // Offen-Überwachung
        if ($oldState === self::ST_VENT && $newState !== self::ST_VENT && $this->ReadAttributeFloat('VentCloseAt') > 0) {
            // Tor hat die Lüftung verlassen: geplantes Schließen verwerfen
            $this->WriteAttributeFloat('VentCloseAt', 0.0);
            $this->SetTimerInterval('VentCloseTimer', 0);
        }
        if ($newState === self::ST_CLOSED) {
            $this->SetTimerInterval('OpenTooLongTimer', 0);
        } elseif ($oldState === self::ST_CLOSED) {
            $this->WriteAttributeInteger('OpenNotifyCount', 0);
            $this->WriteAttributeFloat('OpenNotifyLast', 0.0);
            if ($this->ReadPropertyInteger('OpenTooLongMin') > 0) {
                $this->SetTimerInterval('OpenTooLongTimer', $this->ReadPropertyInteger('OpenTooLongMin') * 60000);
            }
        }

        if ($oldState !== $newState) {
            $this->SendDebug('Status', self::STATE_NAMES[$oldState] . ' -> ' . self::STATE_NAMES[$newState], 0);
            if (!$silent && in_array($newState, [self::ST_CLOSED, self::ST_OPEN, self::ST_VENT], true)) {
                $this->notify('Garage', 'Tor ist jetzt ' . self::STATE_NAMES[$newState] . '.', 'NotifyMovement');
            }
            if ($oldState === self::ST_CLOSED) {
                $this->WriteAttributeFloat('OpenSince', $now);
            }
            if (!$silent) {
                $this->alexaOnState($newState);
            }
        }
        $this->updateTile();
    }

    private function state(): int
    {
        return (int) $this->GetValue('Status');
    }

    private function currentPosition(): float
    {
        $state = $this->state();
        $start = $this->ReadAttributeFloat('PositionStart');
        $elapsed = (microtime(true) - $this->ReadAttributeFloat('MotionStart')) * 1000;
        switch ($state) {
            case self::ST_CLOSED:
                return 0.0;
            case self::ST_OPEN:
                return 100.0;
            case self::ST_OPENING:
                return min(100.0, $start + $elapsed / max(1, $this->runtimeOpen()) * 100);
            case self::ST_CLOSING:
                return max(0.0, $start - $elapsed / max(1, $this->runtimeClose()) * 100);
            default:
                return $start;
        }
    }

    private function initState(): void
    {
        $this->cancelSequence();
        $this->WriteAttributeString('LearnMode', '');
        $this->SetTimerInterval('ConfirmTimer', 0);
        $this->startMark('', false);
        $state = $this->state();
        $bottom = $this->bottomClosed();

        if ($bottom === false && $this->sensorClosed() && !in_array($state, [self::ST_VENT, self::ST_STOPPED], true)) {
            // Tor steht unter dem Sensor, aber nicht ganz unten
            $wasClosed = $state === self::ST_CLOSED;
            $this->applyState($wasClosed ? self::ST_VENT : self::ST_UNKNOWN, 1, $this->ventPosition(), true);
            $this->addLog('Modul', 'Status ' . (self::STATE_NAMES[$state] ?? '?') . ' -> ' . self::STATE_NAMES[$this->state()] . ' (Kontakt unten meldet nicht zu)');
            return;
        }
        if ($this->sensorClosed()) {
            if ($bottom !== true && in_array($state, [self::ST_VENT, self::ST_STOPPED, self::ST_OPEN], true) && $this->ReadAttributeBoolean('StandContact')) {
                // Kontakt meldete schon beim Anhalten "zu" (z. B. niedrige Lüftung): Position bleibt
                $this->SetTimerInterval('MotionTimer', 0);
                $this->SetTimerInterval('PositionTimer', 0);
                $this->SetValue('Position', (int) round($this->currentPosition()));
                return;
            }
            if ($state !== self::ST_CLOSED) {
                $this->addLog('Modul', 'Status ' . (self::STATE_NAMES[$state] ?? '?') . ' -> Geschlossen (Kontakt meldet zu)');
            }
            // Ohne Ansage: Das ist eine Korrektur nach Neustart oder "Übernehmen", keine Fahrt
            $this->applyState(self::ST_CLOSED, -1, null, true);
            return;
        }
        if (in_array($state, [self::ST_CLOSED, self::ST_OPENING, self::ST_CLOSING], true)) {
            $this->applyState(self::ST_UNKNOWN, $this->ReadAttributeInteger('Direction'));
            $this->addLog('Modul', 'Status nach Neustart unbekannt (Tor nicht zu)');
            return;
        }
        // Stehender Zustand (Offen, Gestoppt, Lüftung, Unbekannt, Störung) bleibt erhalten
        $this->SetTimerInterval('MotionTimer', 0);
        $this->SetTimerInterval('PositionTimer', 0);
        $this->SetValue('Position', (int) round($this->currentPosition()));
    }

    // ------------------------------------------------------------------
    // Ereignisse
    // ------------------------------------------------------------------

    /**
     * Die Position ergibt sich aus der Laufzeit. Der Kontakt sitzt an einer festen Stelle
     * und ist die Sensormarke: Fährt das Tor daran vorbei, ist die Position dort bekannt.
     * Er erkennt auch Bedienung von außen (Handsender, Wandtaster) und ein Wiederauffahren
     * beim Schließen. Beim Vorbeifahren darf er flackern, ohne den Status umzuwerfen.
     */
    private function onSensor(bool $closed): void
    {
        $this->SetValue('Contact', $closed);
        $this->SetTimerInterval('SettleTimer', 0);
        $settling = $this->GetBuffer('Settling') === '1';
        $this->SetBuffer('Settling', '');
        if ($closed) {
            if ($settling && in_array($this->state(), [self::ST_VENT, self::ST_STOPPED], true)) {
                // Kurzes Flackern unter der Marke: Status bleibt, die Meldung danach entscheidet
                $this->updateTile();
                return;
            }
            $this->onSensorClosed($this->state());
        } else {
            $this->onSensorOpen($this->state());
        }
        $this->updateTile();
    }

    private function onSensorClosed(int $state): void
    {
        if ($this->ReadAttributeString('LearnMode') === 'close') {
            // Für das Einlernen merken, wie lange das Tor nach "Kontakt zu" noch fährt.
            // Nur die erste Meldung zählt, danach kann der Kontakt flackern.
            if ($this->ReadAttributeFloat('LearnSensorAt') <= 0) {
                $this->WriteAttributeFloat('LearnSensorAt', microtime(true));
                $this->addLog('Einlernen', 'Kontakt meldet zu, Tor fährt bis zur Endlage weiter');
            }
            return;
        }
        if ($this->ReadAttributeString('LearnMode') === 'open') {
            return;
        }
        switch ($state) {
            case self::ST_CLOSED:
                return;

            case self::ST_CLOSING:
                $late = $this->GetBuffer('LateClose') === '1'; // Laufzeit ist schon abgelaufen
                if ($this->ReadAttributeFloat('MarkAt') > 0 && !$late) {
                    return; // Marke ist schon durch, der Kontakt flackert nur
                }
                $this->WriteAttributeFloat('MarkAt', microtime(true));
                if ($late || $this->markMs('MarkDown') > 0) {
                    $this->applyState(self::ST_CLOSING, -1, $this->leadPosition());
                }
                $this->addLog('Sensor', 'Kontakt meldet zu, Endlage folgt über die Laufzeit');
                return;

            case self::ST_OPENING:
                $rest = $this->confirmMs() - $this->sinceMotion();
                if ($rest > 0) {
                    // Tor kann noch nicht sicher an der Marke vorbei sein: kein Schließen, nur Flackern
                    $this->SetTimerInterval('ConfirmTimer', (int) max(500, $rest));
                    $this->SendDebug('Sensor', 'Kontakt meldet beim Auffahren kurz zu, Fahrt läuft weiter', 0);
                    return;
                }
                break;

            case self::ST_VENT:
            case self::ST_STOPPED:
                if ($this->sinceMotion() < self::SETTLE_MS) {
                    $this->WriteAttributeBoolean('StandContact', true); // Tor kommt gerade zum Stehen
                    return;
                }
                break;
        }
        // Tor schließt ohne passenden Status (Handsender, Wandtaster oder Referenzfahrt)
        $wasUnsafe = in_array($state, [self::ST_FAULT, self::ST_UNKNOWN], true);
        if (!$wasUnsafe) {
            $this->cancelSequence();
        }
        $this->closeFromMark(!$wasUnsafe);
        $this->addLog('Sensor', 'Kontakt meldet zu, ' . ($wasUnsafe ? 'Status wird wieder verlässlich' : 'Tor wird von außen geschlossen'));
    }

    private function onSensorOpen(int $state): void
    {
        $standing = $this->sinceMotion() < self::SETTLE_MS;
        $this->WriteAttributeBoolean('StandContact', false);
        if ($this->ReadAttributeString('LearnMode') !== '') {
            $this->SetTimerInterval('ConfirmTimer', 0);
            if ($this->ReadAttributeString('LearnMode') === 'open') {
                $this->WriteAttributeFloat('MarkAt', microtime(true));
            }
            return;
        }
        switch ($state) {
            case self::ST_OPENING:
                $this->SetTimerInterval('ConfirmTimer', 0);
                $this->WriteAttributeFloat('MarkAt', microtime(true));
                $this->correctOpening();
                return;

            case self::ST_VENT:
            case self::ST_STOPPED:
                if ($standing) {
                    return; // Tor kommt gerade zum Stehen
                }
                $this->SetBuffer('Settling', '1');
                $this->SetTimerInterval('SettleTimer', self::SETTLE_MS);
                return;

            case self::ST_CLOSING:
                // Flackern oder Wiederauffahren: erst nach der Beruhigungszeit entscheiden
                $this->SetBuffer('Settling', '1');
                $this->SetTimerInterval('SettleTimer', self::SETTLE_MS);
                return;

            case self::ST_CLOSED:
                if ($this->bottomClosed() === true) {
                    $this->SetBuffer('Settling', '1');
                    $this->SetTimerInterval('SettleTimer', self::SETTLE_MS); // Kontakte widersprechen sich
                    return;
                }
                $this->openedFromClosed();
                return;
        }
        // Offen, Unbekannt, Störung: nichts zu tun
    }

    /** Kontakt meldet seit der Beruhigungszeit "nicht zu", obwohl das Tor schließen oder stehen sollte. */
    private function onSettleTimer(): void
    {
        $this->SetTimerInterval('SettleTimer', 0);
        $settling = $this->GetBuffer('Settling') === '1';
        $this->SetBuffer('Settling', '');
        // Auch von der Kachel aufrufbar: ohne vorherige Kontaktmeldung nichts tun
        if (!$settling || $this->sensorClosed() || $this->ReadAttributeString('LearnMode') !== '') {
            return;
        }
        $position = min(100.0, $this->markPosition() + self::SETTLE_MS / max(1, $this->runtimeOpen()) * 100);
        switch ($this->state()) {
            case self::ST_CLOSING:
                // Tor ist beim Schließen wieder aufgefahren (Lichtschranke, Hindernis)
                $this->cancelSequence();
                $this->startMark('', true);
                $this->applyState(self::ST_OPENING, 1, $position);
                $this->addLog('Sensor', 'Tor fährt beim Schließen wieder auf (Lichtschranke/Hindernis?)');
                $this->notify('Garage: Tor wieder aufgefahren', 'Das Tor ist beim Schließen wieder aufgefahren (Lichtschranke oder Hindernis?).', 'NotifyFault', 1);
                return;

            case self::ST_VENT:
                $this->cancelSequence();
                $this->startMark('', true);
                $this->applyState(self::ST_OPENING, 1, $position);
                $this->addLog('Sensor', 'Achtung: Tor fährt aus der Lüftung weiter auf');
                $this->notify('Garage öffnet aus der Lüftung', 'Das Tor sollte in Lüftung stehen, fährt aber weiter auf (Handsender benutzt?). Bitte prüfen, es schließt nicht von selbst.', 'NotifyFault', 1);
                return;

            case self::ST_STOPPED:
                $this->cancelSequence();
                $this->startMark('', true);
                $this->applyState(self::ST_OPENING, 1, $position);
                $this->reportExternalOpening('Sensor');
                return;

            case self::ST_CLOSED:
                $this->openedFromClosed();
        }
    }

    /** Status ist "zu", aber der Kontakt meldet "nicht zu": Tor ist aufgefahren. */
    private function openedFromClosed(): void
    {
        $sinceImpulse = (microtime(true) - $this->ReadAttributeFloat('LastImpulse')) * 1000;
        if ($this->ReadAttributeString('MarkRun') === 'up' && $sinceImpulse < $this->runtimeOpen()) {
            // Eigener Impuls, der Kontakt kam nur sehr spät
            $this->WriteAttributeFloat('MarkAt', microtime(true));
            $this->applyState(self::ST_OPENING, 1, $sinceImpulse / max(1, $this->runtimeOpen()) * 100);
            $this->addLog('Sensor', 'Tor hat sich geöffnet');
            $this->reportNight();
            return;
        }
        $this->startMark('', true);
        $this->WriteAttributeFloat('MarkAt', microtime(true));
        $this->applyState(self::ST_OPENING, 1, $this->markPosition());
        $lowClose = $this->ReadAttributeFloat('LowCloseAt');
        $this->WriteAttributeFloat('LowCloseAt', 0.0);
        if ($lowClose > 0 && (microtime(true) - $lowClose) * 1000 < $this->runtimeOpen()) {
            $this->reportWrongWay();
            return;
        }
        $this->reportExternalOpening('Sensor');
    }

    /** Tor fährt nach dem eigenen Schließ-Impuls auf. Nur melden, keinen Impuls nachsenden. */
    private function reportWrongWay(): void
    {
        $this->addLog('Sensor', 'ACHTUNG: Tor fährt nach dem Schließ-Impuls auf, statt zu schließen');
        $this->notify('ACHTUNG: Garage öffnet', 'Das Tor sollte schließen, fährt aber auf. Vermutlich war es schon zu (Handsender des Antriebs benutzt?). Es schließt nicht von selbst, bitte prüfen und schließen.', 'NotifyFault', 1);
        if ($this->GetValue('AlexaActive')) {
            $this->alexaAnnounce('Achtung, das Garagentor öffnet sich, statt zu schließen.');
        }
        $this->reportNight();
    }

    private function reportExternalOpening(string $source): void
    {
        $this->addLog($source, 'Tor öffnet ohne Modulbefehl (Handsender/Wandtaster)');
        $this->notify('Garage', 'Tor wurde ohne Modulbefehl geöffnet (Handsender oder Wandtaster).', 'NotifyExternal');
        $this->reportNight();
    }

    private function reportNight(): void
    {
        if ($this->inTimeWindow($this->ReadPropertyString('NightFrom'), $this->ReadPropertyString('NightTo'), false)) {
            $this->notify('Garage nachts geöffnet', 'Das Garagentor wurde um ' . date('H:i') . ' Uhr geöffnet.', 'NotifyNight', 1);
        }
    }

    /** Position beim Auffahren an der Sensormarke richtigstellen. */
    private function correctOpening(): void
    {
        $known = $this->markMs('MarkUp');
        if ($this->ReadAttributeString('MarkRun') === 'up') {
            $elapsed = $this->sinceMotion();
            if ($known <= 0 || abs($elapsed - $known) > 0.3 * $known) {
                return; // noch nicht gelernt oder nur Flackern vor der Marke
            }
        } elseif ($known <= 0 && !$this->ReadAttributeBoolean('External')) {
            return;
        }
        $this->applyState(self::ST_OPENING, 1, $this->markPosition());
    }

    /** Tor ist beim Schließen gerade an der Sensormarke: restliche Fahrt bis zur Endlage. */
    private function closeFromMark(bool $external): void
    {
        $this->startMark('', $external);
        $this->WriteAttributeFloat('MarkAt', microtime(true));
        $this->applyState(self::ST_CLOSING, -1, $this->leadPosition());
    }

    private function onSafetyTimer(): void
    {
        $this->SetTimerInterval('SafetyTimer', 0);
        if ($this->state() !== self::ST_CLOSING || $this->closedConfirmed()) {
            return;
        }
        $this->cancelSequence();
        if ($this->ReadAttributeBoolean('External') && $this->sensorClosed()) {
            // Nur mit Kontakt unten möglich: von Hand unter dem Sensor angehalten
            $this->applyState(self::ST_STOPPED, -1, $this->ventPosition());
            $this->addLog('Sensor', 'Tor steht unter dem Sensor, ist aber nicht ganz zu');
            return;
        }
        $this->applyState(self::ST_FAULT, -1);
        $this->addLog('Modul', 'Störung: Laufzeit Zu abgelaufen, Kontakt meldet nicht zu');
        $this->notify('Garage: Störung', 'Das Tor sollte laut Laufzeit zu sein, der Kontakt meldet aber nicht zu. Bitte vor Ort prüfen.', 'NotifyFault', 1);
    }

    /** Optionaler Kontakt unten hat umgeschaltet und ist seit der Entprellzeit stabil. */
    private function onBottomTimer(): void
    {
        $this->SetTimerInterval('BottomTimer', 0);
        $bottom = $this->bottomClosed();
        if ($bottom === null || $this->ReadAttributeString('LearnMode') !== '') {
            return;
        }
        $state = $this->state();
        if (!$bottom) {
            if ($state === self::ST_CLOSED) {
                $this->startMark('', true);
                $this->applyState(self::ST_OPENING, 1, self::BOTTOM_MS / max(1, $this->runtimeOpen()) * 100);
                $this->reportExternalOpening('Kontakt unten');
            }
            return;
        }
        if ($state === self::ST_CLOSED) {
            return;
        }
        if (!$this->sensorClosed()) {
            $this->addLog('Kontakt unten', 'Meldet ganz zu, der obere Kontakt aber nicht zu. Bitte Kontakte prüfen');
            return;
        }
        $steps = json_decode($this->ReadAttributeString('Sequence'), true) ?: [];
        if (count($steps) > 0 && $this->ReadAttributeInteger('SeqGoal') === self::CMD_OPEN && $state === self::ST_CLOSING) {
            return; // Öffnen aus der Lüftung läuft, die Sequenz berücksichtigt den Kontakt selbst
        }
        if (count($steps) > 0 && $steps[0]['t'] !== 'closed') {
            $this->cancelSequence(); // Tor ist unten, geplante Impulse passen nicht mehr
        }
        $this->reachedClosed('Tor geschlossen (Kontakt unten)');
    }

    private function reachedClosed(string $message): void
    {
        $this->powerClosed();
        $this->commitMark('down');
        $this->applyState(self::ST_CLOSED, -1);
        $this->addLog('Modul', $message);
        if (!$this->sequenceActive()) {
            return;
        }
        $steps = json_decode($this->ReadAttributeString('Sequence'), true) ?: [];
        if ($steps[0]['t'] !== 'closed' && $this->ReadAttributeInteger('SeqGoal') === self::CMD_OPEN) {
            // Öffnen aus niedriger Lüftung: Tor ist schon unten, nach der Pause genügt ein Impuls
            $steps = [['t' => 'wait', 'ms' => $this->ReadPropertyInteger('PauseMs')], ['t' => 'imp']];
            $this->WriteAttributeFloat('SeqDue', 0.0);
            $this->WriteAttributeString('Sequence', json_encode($steps));
        }
        $this->processSequence();
    }

    // ------------------------------------------------------------------
    // Sensormarke
    // ------------------------------------------------------------------

    private function startMark(string $run, bool $external): void
    {
        $this->WriteAttributeString('MarkRun', $run);
        $this->WriteAttributeFloat('MarkAt', 0.0);
        $this->WriteAttributeBoolean('External', $external);
    }

    /** Fahrt ist vollständig: Zeit vom Impuls bis zur Marke übernehmen. */
    private function commitMark(string $run): void
    {
        $at = $this->ReadAttributeFloat('MarkAt');
        if ($this->ReadAttributeString('MarkRun') === $run && $at > 0 && !$this->powerLocked()) { // nach Stromausfall nichts Falsches lernen
            $this->saveMark($run, (int) round(($at - $this->ReadAttributeFloat('LastImpulse')) * 1000));
        }
        $this->startMark('', false);
    }

    private function saveMark(string $run, int $ms): void
    {
        $runtime = $run === 'up' ? $this->runtimeOpen() : $this->runtimeClose();
        if ($ms < 500 || $ms > 0.95 * $runtime) {
            return; // unplausibel, z. B. unterwegs angehalten
        }
        $attribute = $run === 'up' ? 'MarkUp' : 'MarkDown';
        $list = json_decode($this->ReadAttributeString($attribute), true) ?: [];
        $list[] = $ms;
        $this->WriteAttributeString($attribute, json_encode(array_slice($list, -5)));
    }

    /** Gelernte Zeit bis zur Marke (Median der letzten Fahrten) oder 0. */
    private function markMs(string $attribute): int
    {
        $list = json_decode($this->ReadAttributeString($attribute), true) ?: [];
        if (count($list) === 0) {
            return 0;
        }
        sort($list);
        return (int) $list[intdiv(count($list), 2)];
    }

    /** Höhe der Marke in Prozent der Laufzeit Auf. */
    private function markPosition(): float
    {
        $up = $this->markMs('MarkUp');
        return $up > 0 ? min(95.0, $up / max(1, $this->runtimeOpen()) * 100) : $this->leadPosition();
    }

    /** Restliche Fahrt nach "Kontakt zu" in Prozent der Laufzeit Zu. */
    private function leadPosition(): float
    {
        $down = $this->markMs('MarkDown');
        $lead = $down > 0 ? $this->runtimeClose() - $down : $this->ReadPropertyInteger('SensorLeadMs');
        return min(95.0, max(0, $lead) / max(1, $this->runtimeClose()) * 100);
    }

    /** So lange darf der Kontakt nach dem Losfahren noch "zu" melden. */
    private function confirmMs(): int
    {
        $up = $this->markMs('MarkUp');
        return (int) max($this->ReadPropertyInteger('ConfirmMs'), 0.6 * $this->runtimeOpen(), $up > 0 ? $up + 3000 : 0);
    }

    private function sinceMotion(): float
    {
        return (microtime(true) - $this->ReadAttributeFloat('MotionStart')) * 1000;
    }

    private function ventMs(): int
    {
        $percent = $this->ReadPropertyInteger('VentPercent');
        return $percent > 0 ? (int) round($percent / 100 * $this->runtimeOpen()) : $this->ReadPropertyInteger('VentMs');
    }

    private function ventPosition(): float
    {
        return min(100.0, $this->ventMs() / max(1, $this->runtimeOpen()) * 100);
    }

    private function onButton(int $variableID, $value): void
    {
        if (is_bool($value) && !$value) {
            return;
        }
        $actions = [];
        foreach ($this->getButtons() as $button) {
            if ($button['VariableID'] === $variableID) {
                $actions[] = $button['Action'];
            }
        }
        if (count($actions) === 0) {
            return;
        }

        // Wiederholte Meldungen bei gehaltenem Taster (PRESS_LONG) zusammenfassen
        $times = json_decode($this->ReadAttributeString('ButtonTimes'), true) ?: [];
        $now = microtime(true);
        $last = $times[(string) $variableID] ?? 0;
        $times[(string) $variableID] = $now;
        $this->WriteAttributeString('ButtonTimes', json_encode($times));
        if ($now - $last < self::BUTTON_DEBOUNCE) {
            return;
        }

        $source = 'Taster ' . IPS_GetName(IPS_GetParent($variableID)) . '/' . IPS_GetName($variableID);

        $actions = array_unique($actions);
        if ($this->sequenceActive()) {
            // Während einer laufenden Folge zählt nur eine Aktion, Stopp zuerst
            $actions = in_array(self::CMD_STOP, $actions, true) ? [self::CMD_STOP] : array_slice($actions, 0, 1);
        }
        foreach ($actions as $action) {
            $this->runCommand((int) $action, $source, true);
        }
    }

    /**
     * Taste eines Handsenders. Gehaltene Tasten senden PRESS_LONG laufend, das zählt als ein
     * Druck. Alle Handsender teilen sich eine kurze Sperre, damit zwei fast gleichzeitige
     * Drücke nicht zwei Impulse auslösen.
     */
    private function onRemote(int $variableID, $value, array $key): void
    {
        if (is_bool($value) && !$value) {
            return;
        }
        $times = json_decode($this->ReadAttributeString('ButtonTimes'), true) ?: [];
        $now = microtime(true);
        $last = $times[(string) $variableID] ?? 0;
        $times[(string) $variableID] = $now;
        $this->WriteAttributeString('ButtonTimes', json_encode($times));
        // Derselbe Handsender darf nach 1 s schon stoppen, der andere erst nach der längeren Sperre
        $lock = $this->ReadAttributeInteger('RemoteRow') === $key['Row'] ? self::BUTTON_DEBOUNCE : self::REMOTE_LOCK;
        if ($now - $last < ($key['Long'] ? self::REMOTE_HOLD : self::BUTTON_DEBOUNCE)
            || $now - $this->ReadAttributeFloat('RemoteAt') < $lock) {
            return;
        }
        $this->WriteAttributeInteger('RemoteRow', $key['Row']);
        $this->WriteAttributeFloat('RemoteAt', $now);

        $this->runCommand($key['Action'], $key['Source'], true);
    }

    private function onMotionTimer(): void
    {
        $this->SetTimerInterval('MotionTimer', 0);
        $state = $this->state();
        if ($state === self::ST_OPENING) {
            if ($this->ReadAttributeString('LearnMode') === 'open') {
                $this->WriteAttributeString('LearnMode', '');
                $this->addLog('Einlernen', 'Messung Laufzeit Auf nach 120 s abgebrochen');
            }
            if ($this->sensorClosed()) {
                $this->openingFailed();
                return;
            }
            $this->powerOpened();
            $this->commitMark('up');
            $this->applyState(self::ST_OPEN, 1);
            $this->addLog('Modul', 'Tor offen (Laufzeit abgelaufen)');
        } elseif ($state === self::ST_CLOSING) {
            if ($this->ReadAttributeString('LearnMode') === 'close') {
                $this->WriteAttributeString('LearnMode', '');
                $this->addLog('Einlernen', 'Messung Laufzeit Zu nach 120 s abgebrochen');
            }
            if (!$this->closedConfirmed()) {
                // "Geschlossen" gilt erst, wenn der Kontakt es bestätigt, spätestens nach der Toleranz
                $this->SetTimerInterval('PositionTimer', 0);
                $this->SetTimerInterval('SafetyTimer', max(500, $this->ReadPropertyInteger('ToleranceMs')));
                $this->SetBuffer('LateClose', '1');
                return;
            }
            $this->reachedClosed('Tor geschlossen (Laufzeit abgelaufen)');
        }
    }

    private function onConfirmTimer(): void
    {
        $this->SetTimerInterval('ConfirmTimer', 0);
        if ($this->state() === self::ST_OPENING && $this->sensorClosed()) {
            if ($this->ReadAttributeString('LearnMode') !== '') {
                // Beim Einlernen nicht abbrechen, nur hinweisen
                $this->addLog('Einlernen', 'Hinweis: Kontakt meldet nach ' . round($this->ReadPropertyInteger('ConfirmMs') / 1000) . ' s noch "zu", Messung läuft weiter');
                return;
            }
            $this->openingFailed();
        }
    }

    /** Der Kontakt meldet "zu", obwohl das Tor längst an der Sensormarke vorbei sein müsste. */
    private function openingFailed(): void
    {
        $this->cancelSequence();
        $this->endVentClose();
        $bottom = $this->bottomClosed();
        $external = $this->ReadAttributeBoolean('External');
        $fromClosed = $external || $this->ReadAttributeString('MarkRun') === 'up';

        if ($bottom === false) {
            // Tor steht zwischen ganz zu und dem Sensor
            if ($external) {
                $this->applyState(self::ST_VENT, 1, $this->ventPosition());
                $this->addLog('Sensor', 'Tor steht in Lüftung (ohne Modulbefehl)');
                return;
            }
            $this->applyState(self::ST_STOPPED, 1, min($this->currentPosition(), $this->markPosition()));
            $this->addLog('Modul', 'Störung: Tor ist beim Öffnen unter dem Sensor stehen geblieben');
            $this->notify('Garage: Störung', 'Das Tor ist beim Öffnen stehen geblieben. Bitte vor Ort prüfen.', 'NotifyFault', 1);
            return;
        }
        if ($this->ReadAttributeFloat('MarkAt') > 0 && $bottom === null) {
            // Tor war schon an der Marke und fährt wieder zu
            $this->closeFromMark(true);
            $this->addLog('Sensor', 'Kontakt meldet wieder zu, Tor fährt zu');
            return;
        }
        // Keine Ansage "geschlossen": Das Tor sollte öffnen
        $this->applyState($fromClosed || $bottom === true ? self::ST_CLOSED : self::ST_UNKNOWN, -1, null, true);
        if ($external) {
            $this->addLog('Sensor', 'Tor ist wieder zu');
            return;
        }
        $this->addLog('Modul', 'Störung: Tor ist nicht aufgefahren');
        $this->notify('Garage: Tor nicht geöffnet', 'Das Tor ist nicht aufgefahren. Vielleicht stand es in Lüftung (Handsender) und ist zugefahren, oder es hat nicht reagiert. Bitte prüfen und dann noch einmal öffnen.', 'NotifyFault', 1);
    }

    private function onOpenTooLongTimer(): void
    {
        $this->SetTimerInterval('OpenTooLongTimer', 0);
        if ($this->state() === self::ST_CLOSED) {
            return;
        }
        $since = $this->ReadAttributeFloat('OpenSince');
        $minutes = $since > 0 ? (int) round((microtime(true) - $since) / 60) : $this->ReadPropertyInteger('OpenTooLongMin');
        $count = $this->ReadAttributeInteger('OpenNotifyCount') + 1;
        $this->WriteAttributeInteger('OpenNotifyCount', $count);
        $this->WriteAttributeFloat('OpenNotifyLast', microtime(true));
        $this->addLog('Modul', 'Tor seit ' . $minutes . ' Minuten nicht geschlossen' . ($count > 1 ? ' (Erinnerung ' . ($count - 1) . ')' : ''));
        $this->notify('Garage noch offen', 'Das Garagentor ist seit ' . $minutes . ' Minuten nicht geschlossen (' . self::STATE_NAMES[$this->state()] . ').', 'NotifyOpenTooLong');
        if ($this->GetValue('AlexaActive') && ($this->state() !== self::ST_VENT || $this->ReadPropertyBoolean('AlexaRepeatVent'))) {
            $this->alexaAnnounce($this->alexaText('AlexaTextRepeat'));
        }

        // Erinnerungen: nach der ersten Meldung bis zu N weitere im Abstand von X Minuten
        $repeatMin = $this->ReadPropertyInteger('OpenTooLongRepeatMin');
        if ($repeatMin > 0 && $count <= $this->ReadPropertyInteger('OpenTooLongRepeatCount')) {
            $this->SetTimerInterval('OpenTooLongTimer', $repeatMin * 60000);
        }
    }

    /** Nach einem Neustart von Symcon die Offen-Überwachung dort fortsetzen, wo sie war. */
    private function resumeOpenTooLong(): void
    {
        $this->SetTimerInterval('OpenTooLongTimer', 0);
        $firstMin = $this->ReadPropertyInteger('OpenTooLongMin');
        $since = $this->ReadAttributeFloat('OpenSince');
        if ($this->state() === self::ST_CLOSED || $firstMin <= 0 || $since <= 0) {
            return;
        }
        $count = $this->ReadAttributeInteger('OpenNotifyCount');
        if ($count === 0) {
            $due = $since + $firstMin * 60;
        } else {
            $repeatMin = $this->ReadPropertyInteger('OpenTooLongRepeatMin');
            if ($repeatMin <= 0 || $count > $this->ReadPropertyInteger('OpenTooLongRepeatCount')) {
                return; // alle Meldungen schon verschickt
            }
            $due = $this->ReadAttributeFloat('OpenNotifyLast') + $repeatMin * 60;
        }
        $this->SetTimerInterval('OpenTooLongTimer', (int) max(5000, ($due - microtime(true)) * 1000));
    }

    // ------------------------------------------------------------------
    // Einlernen der Laufzeiten
    // ------------------------------------------------------------------

    /**
     * Eine gemessene Laufzeit gilt sofort (Attribut) und wird kurz danach dauerhaft in
     * das Formularfeld "Laufzeit Auf/Zu" geschrieben. Ein geöffnetes Formular bekommt den
     * neuen Wert ebenfalls, damit ein späteres "Übernehmen" ihn nicht überschreibt.
     */
    private function saveLearnedRuntime(string $which, int $ms): void
    {
        $property = $which === 'open' ? 'RuntimeOpen' : 'RuntimeClose';
        $this->WriteAttributeInteger($which === 'open' ? 'LearnedOpen' : 'LearnedClose', $ms);
        $this->UpdateFormField($property, 'value', $ms);
        if ($which === 'close' && $this->ReadAttributeInteger('LearnedLead') > 0) {
            $this->UpdateFormField('SensorLeadMs', 'value', $this->ReadAttributeInteger('LearnedLead'));
        }
        $this->UpdateFormField('LearnedInfo', 'caption', $this->learnedInfo());
        // Außerhalb des laufenden Ereignisses speichern (ApplyChanges lädt die Instanz neu)
        $this->SetTimerInterval('PersistTimer', 250);
    }

    private function persistLearnedRuntimes(): void
    {
        $this->SetTimerInterval('PersistTimer', 0);
        $changed = false;
        $learned = false;
        if (!$this->ReadAttributeBoolean('AlexaRepeatMigrated')) {
            $this->WriteAttributeBoolean('AlexaRepeatMigrated', true);
            $aMin = $this->ReadPropertyInteger('AlexaRepeatMin');
            $aCount = $this->ReadPropertyInteger('AlexaRepeatCount');
            $customised = ($aMin !== 10 || $aCount !== 3);
            $untouched = $this->ReadPropertyInteger('OpenTooLongRepeatMin') === 15 && $this->ReadPropertyInteger('OpenTooLongRepeatCount') === 3;
            if ($customised && $untouched) {
                IPS_SetProperty($this->InstanceID, 'OpenTooLongRepeatMin', $aMin);
                IPS_SetProperty($this->InstanceID, 'OpenTooLongRepeatCount', $aCount);
                $changed = true;
                $this->addLog('Modul', 'Alexa-Wiederholung (' . $aMin . ' min, ' . $aCount . 'x) in die Überwachung übernommen');
            }
        }
        if (!$this->ReadAttributeBoolean('HumTimesMigrated')) {
            $changed = $this->migrateHumTimes() || $changed;
        }
        if (!$this->ReadAttributeBoolean('ConditionMigrated')) {
            $changed = $this->migrateConditions() || $changed;
        }
        if ($this->ReadPropertyInteger('VentPercent') <= 0) {
            // Bisherige Lüftungszeit in Prozent der Laufzeit Auf übernehmen
            $ventMs = $this->ReadPropertyInteger('VentMs');
            $percent = (int) min(50, max(1, round($ventMs / max(1, $this->runtimeOpen()) * 100)));
            IPS_SetProperty($this->InstanceID, 'VentPercent', $percent);
            $changed = true;
            $this->addLog('Modul', 'Lüftung umgestellt: ' . $ventMs . ' ms sind jetzt ' . $percent . ' % der Laufzeit Auf');
        }
        foreach (['LearnedOpen' => 'RuntimeOpen', 'LearnedClose' => 'RuntimeClose', 'LearnedLead' => 'SensorLeadMs'] as $attribute => $property) {
            $ms = $this->ReadAttributeInteger($attribute);
            if ($ms > 0) {
                $learned = true;
            }
            if ($ms > 0 && $ms !== $this->ReadPropertyInteger($property)) {
                IPS_SetProperty($this->InstanceID, $property, $ms);
                $changed = true;
            }
        }
        if ($changed) {
            $this->SetBuffer('SkipInit', '1');
            IPS_ApplyChanges($this->InstanceID);
        }
        foreach (['LearnedOpen' => 'RuntimeOpen', 'LearnedClose' => 'RuntimeClose', 'LearnedLead' => 'SensorLeadMs'] as $attribute => $property) {
            if ($this->ReadAttributeInteger($attribute) === $this->ReadPropertyInteger($property)) {
                $this->WriteAttributeInteger($attribute, 0);
            }
        }
        if ($learned) {
            $this->addLog('Einlernen', 'Laufzeiten gespeichert: ' . $this->learnedInfo());
        }
        $this->UpdateFormField('LearnedInfo', 'caption', $this->learnedInfo());
    }

    /**
     * Zeigt eine Meldung im geöffneten Konfigurationsformular. Ein echo in RequestAction
     * würde Symcon als Fehlermeldung ("... on line 5") anzeigen.
     */
    private function formMessage(string $message, bool $debug = true): void
    {
        if ($debug) {
            $this->SendDebug('Formular', $message, 0);
        }
        $this->UpdateFormField('MessageText', 'caption', $message);
        $this->UpdateFormField('MessagePopup', 'visible', true);
    }

    private function runtimeOpen(): int
    {
        $learned = $this->ReadAttributeInteger('LearnedOpen');
        return $learned > 0 ? $learned : $this->ReadPropertyInteger('RuntimeOpen');
    }

    private function runtimeClose(): int
    {
        $learned = $this->ReadAttributeInteger('LearnedClose');
        return $learned > 0 ? $learned : $this->ReadPropertyInteger('RuntimeClose');
    }

    private function learnedInfo(): string
    {
        $s = function (int $ms): string {
            return $ms > 0 ? number_format($ms / 1000, 1, ',', '') . ' s' : 'noch nicht gelernt';
        };
        return 'Aktive Laufzeiten: Auf ' . $s($this->runtimeOpen()) . ', Zu ' . $s($this->runtimeClose())
            . '. Sensor schaltet um nach: Auf ' . $s($this->markMs('MarkUp')) . ', Zu ' . $s($this->markMs('MarkDown'))
            . '. Lüftung: ' . $s($this->ventMs());
    }

    private function learnCloseStart(): void
    {
        if ($this->commandLocked(true)) {
            $this->formMessage('Das Tor wurde gerade erst bedient. Bitte kurz warten und dann erneut starten.');
            return;
        }
        // Der Sensor entscheidet, nicht der berechnete Status: Tor muss ganz offen stehen.
        if ($this->sensorClosed()) {
            $this->formMessage('Der Sensor meldet "zu". Bitte das Tor zuerst ganz öffnen, dann erneut starten.');
            return;
        }
        $this->cancelSequence();
        $this->applyState(self::ST_OPEN, 1);
        $this->WriteAttributeFloat('LearnStart', microtime(true));
        $this->WriteAttributeString('LearnMode', 'close');
        $this->WriteAttributeFloat('CommandAt', microtime(true));
        $this->WriteAttributeBoolean('CommandAuto', false);
        $this->WriteAttributeFloat('LearnSensorAt', 0.0);
        if (!$this->sendImpulse()) {
            $this->WriteAttributeString('LearnMode', '');
            $this->formMessage('Impuls fehlgeschlagen: ' . $this->GetBuffer('ImpulseError'));
            return;
        }
        $this->WriteAttributeFloat('LearnStart', microtime(true));
        $this->addLog('Einlernen', 'Messung Laufzeit Zu gestartet');
        $this->UpdateFormField('LearnedInfo', 'caption', 'Messung Laufzeit Zu läuft ...');
        $this->formMessage('Das Tor schließt. Klicke "Endlage erreicht", sobald das Tor ganz zu ist.');
    }

    private function finishLearnClose(): void
    {
        $this->WriteAttributeString('LearnMode', '');
        $now = microtime(true);
        $ms = (int) (round(($now - $this->ReadAttributeFloat('LearnStart')) * 10) * 100);
        $sensorAt = $this->ReadAttributeFloat('LearnSensorAt');
        if ($sensorAt > $this->ReadAttributeFloat('LearnStart')) {
            $lead = (int) (round(($now - $sensorAt) * 10) * 100);
            $this->WriteAttributeInteger('LearnedLead', $lead);
            $markDown = (int) round(($sensorAt - $this->ReadAttributeFloat('LearnStart')) * 1000);
            $this->addLog('Einlernen', 'Nachlauf nach Kontakt zu: ' . number_format($lead / 1000, 1, ',', '') . ' s');
        }
        $this->addLog('Einlernen', 'Laufzeit Zu gemessen: ' . number_format($ms / 1000, 1, ',', '') . ' s');
        $this->formMessage('Laufzeit Zu gespeichert: ' . number_format($ms / 1000, 1, ',', '') . ' s');
        $this->saveLearnedRuntime('close', $ms);
        $this->WriteAttributeString('MarkDown', '[]');
        if (isset($markDown)) {
            $this->saveMark('down', $markDown);
        }
    }

    /** Manuelles Ende der Messung Zu (zusätzlich zum automatischen Stopp über den Sensor). */
    private function learnCloseStop(): void
    {
        if ($this->ReadAttributeString('LearnMode') !== 'close') {
            $this->formMessage('Es läuft keine Messung. Bitte zuerst "Laufzeit Zu einlernen" starten.');
            return;
        }
        $this->finishLearnClose();
        if (!$this->sensorClosed()) {
            $this->addLog('Einlernen', 'Hinweis: Endlage zu per Button bestätigt, der Sensor meldet aber noch "nicht zu"');
        }
        $this->applyState(self::ST_CLOSED, -1);
    }

    private function learnOpenStart(): void
    {
        if ($this->commandLocked(true)) {
            $this->formMessage('Das Tor wurde gerade erst bedient. Bitte kurz warten und dann erneut starten.');
            return;
        }
        if ($this->ReadAttributeString('LearnMode') !== '' && microtime(true) - $this->ReadAttributeFloat('LearnStart') < 130) {
            $this->formMessage('Es läuft bereits eine Messung. Bitte zuerst "Endlage erreicht" klicken.');
            return;
        }
        if (!$this->sensorClosed() && $this->state() !== self::ST_CLOSED) {
            $this->formMessage('Das Tor ist laut Kontakt und Status nicht zu. Bitte das Tor zuerst ganz schließen, dann erneut starten.');
            return;
        }
        $this->cancelSequence();
        $this->applyState(self::ST_CLOSED, -1);
        // Startzeit vor dem Impuls setzen, damit nichts die Messung als "alt" ansieht
        $this->WriteAttributeFloat('LearnStart', microtime(true));
        $this->WriteAttributeString('LearnMode', 'open');
        $this->WriteAttributeFloat('CommandAt', microtime(true));
        $this->WriteAttributeBoolean('CommandAuto', false);
        if (!$this->sendImpulse()) {
            $this->WriteAttributeString('LearnMode', '');
            $this->formMessage('Impuls fehlgeschlagen: ' . $this->GetBuffer('ImpulseError'));
            return;
        }
        $this->WriteAttributeFloat('LearnStart', microtime(true));
        $this->addLog('Einlernen', 'Messung Laufzeit Auf gestartet');
        $this->UpdateFormField('LearnedInfo', 'caption', 'Messung Laufzeit Auf läuft ...');
        $this->formMessage('Das Tor öffnet. Klicke "Endlage erreicht", sobald das Tor ganz offen steht.');
    }

    private function learnOpenStop(): void
    {
        if ($this->ReadAttributeString('LearnMode') !== 'open') {
            $this->formMessage('Es läuft keine Messung. Bitte zuerst "Laufzeit Auf messen" starten.');
            return;
        }
        $this->WriteAttributeString('LearnMode', '');
        $ms = (int) (round((microtime(true) - $this->ReadAttributeFloat('LearnStart')) * 10) * 100);
        $markAt = $this->ReadAttributeFloat('MarkAt');
        $this->applyState(self::ST_OPEN, 1);
        $this->startMark('', false);
        $this->addLog('Einlernen', 'Laufzeit Auf gemessen: ' . number_format($ms / 1000, 1, ',', '') . ' s');
        $this->saveLearnedRuntime('open', $ms);
        $this->WriteAttributeString('MarkUp', '[]');
        if ($markAt > 0 && !$this->sensorClosed()) {
            $this->saveMark('up', (int) round(($markAt - $this->ReadAttributeFloat('LearnStart')) * 1000));
        }
        $this->formMessage('Laufzeit Auf gespeichert: ' . number_format($ms / 1000, 1, ',', '') . ' s');
    }

    // ------------------------------------------------------------------
    // Benachrichtigungen und Protokoll
    // ------------------------------------------------------------------

    /**
     * @param string $flag     Name der Eigenschaft, die das Ereignis freischaltet
     * @param int    $priority 0 = normal, 1 = hoch (Pushover)
     */
    private function notify(string $title, string $text, string $flag, int $priority = 0): void
    {
        if (!$this->ReadPropertyBoolean($flag)) {
            return;
        }
        $this->SendDebug('Benachrichtigung', $title . ': ' . $text, 0);
        // Im Hintergrund senden, damit Telegram/Pushover nie eine Impulsfolge verzögern
        $payload = json_encode(['title' => $title, 'text' => $text, 'priority' => $priority]);
        IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', \'SendNotification\', ' . var_export($this->keyed($payload), true) . ');');
    }

    private function deliverNotification(string $payload): void
    {
        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return;
        }
        $title = (string) $data['title'];
        $text = (string) $data['text'];
        $priority = (int) $data['priority'];

        if ($this->ReadPropertyBoolean('PushEnabled')) {
            $visuID = $this->ReadPropertyInteger('PushVisuID');
            try {
                if ($visuID > 0 && IPS_InstanceExists($visuID)) {
                    $moduleName = IPS_GetInstance($visuID)['ModuleInfo']['ModuleName'];
                    if (stripos($moduleName, 'WebFront') !== false) {
                        @WFC_PushNotification($visuID, mb_substr($title, 0, 32), mb_substr($text, 0, 256), '', 0);
                    } else {
                        @VISU_PostNotification($visuID, mb_substr($title, 0, 32), mb_substr($text, 0, 256), $priority > 0 ? 'Warning' : 'Information', 0);
                    }
                }
            } catch (\Throwable $e) {
                $this->SendDebug('Push', $e->getMessage(), 0);
            }
        }

        if ($this->ReadPropertyBoolean('TelegramEnabled')) {
            $token = trim($this->ReadPropertyString('TelegramToken'));
            $chat = trim($this->ReadPropertyString('TelegramChatID'));
            if ($token !== '' && $chat !== '') {
                $this->httpPost('https://api.telegram.org/bot' . $token . '/sendMessage', [
                    'chat_id' => $chat,
                    'text'    => $title . "\n" . $text,
                ], 'Telegram');
            }
        }

        if ($this->ReadPropertyBoolean('PushoverEnabled')) {
            $token = trim($this->ReadPropertyString('PushoverToken'));
            $user = trim($this->ReadPropertyString('PushoverUser'));
            if ($token !== '' && $user !== '') {
                $this->httpPost('https://api.pushover.net/1/messages.json', [
                    'token'    => $token,
                    'user'     => $user,
                    'title'    => $title,
                    'message'  => $text,
                    'priority' => $priority,
                ], 'Pushover');
            }
        }
    }

    private function httpPost(string $url, array $fields, string $channel): void
    {
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content'       => http_build_query($fields),
                'timeout'       => 5,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if ($result === false) {
            $this->SendDebug($channel, 'Senden fehlgeschlagen', 0);
            $this->LogMessage($channel . ': Benachrichtigung konnte nicht gesendet werden', KL_WARNING);
            return;
        }
        $this->SendDebug($channel, $result, 0);
    }

    private function rejectCall(string $label, string $reason, bool $notify = true): void
    {
        $this->setLastCaller($label, 'abgelehnt (' . $reason . ')');
        $this->addLog('Anruf', $label . ' abgelehnt: ' . $reason);
        if ($notify) {
            $this->notify('Garage: Anruf abgelehnt', 'Anruf von ' . $label . ' abgelehnt: ' . $reason . '.', 'NotifyCallRejected');
        }
    }

    private function setLastCaller(string $label, string $result): void
    {
        $this->WriteAttributeInteger('LastCallerAt', time());
        if ($this->teachActive() && $this->ReadAttributeString('TeachCaller') !== '') {
            // Anlernmodus: volle Nummer nur hier und im Formular, nie im Protokoll oder in Nachrichten
            $full = $this->ReadAttributeString('TeachCaller');
            if ($label === $this->maskNumber($full)) {
                $label = $full;
            }
        }
        $this->SetValue('LastCaller', date('d.m. H:i') . ' ' . $label . ': ' . $result);
        $this->updateTile();
    }

    private function addLog(string $source, string $message): void
    {
        $this->SendDebug($source, $message, 0);
        $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
        array_unshift($log, ['t' => time(), 's' => $source, 'm' => $message]);
        $this->WriteAttributeString('Log', json_encode(array_slice($this->recentLog($log), 0, $this->logSize())));
        $this->renderLog();
    }

    /** Nur Einträge innerhalb der eingestellten Aufbewahrungszeit. */
    private function recentLog(array $log): array
    {
        $oldest = time() - $this->logDays() * 86400;
        return array_values(array_filter($log, function ($row) use ($oldest) {
            return $row['t'] >= $oldest;
        }));
    }

    private function logDays(): int
    {
        return min(365, max(1, $this->ReadPropertyInteger('LogDays')));
    }

    /** Löscht abgelaufene Protokolleinträge, den letzten Anrufer und alte Absender des Webhooks. */
    private function cleanup(): void
    {
        $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
        $recent = $this->recentLog($log);
        if (count($recent) !== count($log)) {
            $this->WriteAttributeString('Log', json_encode($recent));
            $this->renderLog();
        }
        if ($this->GetValue('LastCaller') !== '' && time() - $this->ReadAttributeInteger('LastCallerAt') > $this->logDays() * 86400) {
            $this->SetValue('LastCaller', '');
            $this->updateTile();
        }
        $senders = $this->hookSenders();
        $this->WriteAttributeString('HookSenders', json_encode($senders, JSON_FORCE_OBJECT));
    }

    // ------------------------------------------------------------------
    // Datenschutz: Rufnummern verdecken, Anlernmodus
    // ------------------------------------------------------------------

    /** Verdeckt eine Rufnummer bis auf die letzten 3 Ziffern. */
    private function maskNumber(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number);
        if ($digits === '') {
            return '';
        }
        return '***' . (strlen($digits) > 3 ? substr($digits, -3) : '');
    }

    /** Einmalig nach dem Update: schon gespeicherte Rufnummern verdecken. */
    private function maskStoredNumbers(): void
    {
        if ($this->ReadAttributeBoolean('NumbersMasked')) {
            return;
        }
        $mask = function (string $text): string {
            $text = preg_replace('/(?<=\S) \(\d{3,}\)/', '', $text); // "Name (Nummer)" -> "Name"
            return preg_replace_callback('/\d{5,}/', function ($m) {
                return $this->maskNumber($m[0]);
            }, $text);
        };
        $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
        foreach ($log as $index => $row) {
            if (strpos($row['s'], 'Anruf') === 0) {
                $log[$index]['s'] = $mask($row['s']);
                $log[$index]['m'] = $mask($row['m']);
            }
        }
        $this->WriteAttributeString('Log', json_encode($log));
        if ($this->GetValue('LastCaller') !== '') {
            $this->SetValue('LastCaller', $mask($this->GetValue('LastCaller')));
            $this->WriteAttributeInteger('LastCallerAt', time());
        }
        $this->WriteAttributeBoolean('NumbersMasked', true);
    }

    private function teachActive(): bool
    {
        return time() < $this->ReadAttributeInteger('TeachUntil');
    }

    private function startTeach(): void
    {
        $this->endTeach();
        $this->WriteAttributeInteger('TeachUntil', time() + self::TEACH_SECONDS);
        $this->SetTimerInterval('TeachTimer', self::TEACH_SECONDS * 1000);
        $this->addLog('Formular', 'Anlernmodus für Rufnummern gestartet (' . (self::TEACH_SECONDS / 60) . ' Minuten)');
        $this->UpdateFormField('TeachInfo', 'caption', $this->teachInfo());
    }

    private function teachCaller(string $number): void
    {
        $this->WriteAttributeString('TeachCaller', $number);
        $this->UpdateFormField('TeachInfo', 'caption', $this->teachInfo());
    }

    private function endTeach(): void
    {
        $this->SetTimerInterval('TeachTimer', 0);
        $full = $this->ReadAttributeString('TeachCaller');
        $wasActive = $this->ReadAttributeInteger('TeachUntil') > 0;
        $this->WriteAttributeInteger('TeachUntil', 0);
        $this->WriteAttributeString('TeachCaller', '');
        if ($full !== '') {
            $this->SetValue('LastCaller', str_replace($full, $this->maskNumber($full), $this->GetValue('LastCaller')));
            $this->updateTile();
        }
        if ($wasActive) {
            $this->addLog('Formular', 'Anlernmodus beendet, Rufnummern werden wieder verdeckt');
        }
        $this->UpdateFormField('TeachInfo', 'caption', $this->teachInfo());
    }

    /** Nach Neustart oder "Übernehmen": Restzeit weiterlaufen lassen oder beenden. */
    private function resumeTeach(): void
    {
        $until = $this->ReadAttributeInteger('TeachUntil');
        if ($until <= 0) {
            return;
        }
        if ($until <= time()) {
            $this->endTeach();
            return;
        }
        $this->SetTimerInterval('TeachTimer', ($until - time()) * 1000);
    }

    private function teachInfo(): string
    {
        if (!$this->teachActive()) {
            return 'Anlernmodus aus: Fremde Rufnummern werden verdeckt.';
        }
        $number = $this->ReadAttributeString('TeachCaller');
        return 'Anlernmodus aktiv bis ' . date('H:i', $this->ReadAttributeInteger('TeachUntil')) . ' Uhr. '
            . ($number !== '' ? 'Letzte unbekannte Nummer: ' . $number : 'Jetzt mit dem neuen Telefon die Garagen-Rufnummer anrufen.');
    }

    // ------------------------------------------------------------------
    // Garagen-Rufnummer
    // ------------------------------------------------------------------

    private function targetNumbers(): array
    {
        return array_filter(array_map('trim', explode(',', $this->ReadPropertyString('TargetNumbers'))));
    }

    /** Anrufe sind eingerichtet, aber keine Garagen-Rufnummer eingetragen: Dann zählt jede angerufene Nummer. */
    private function targetMissing(): bool
    {
        return count($this->targetNumbers()) === 0
            && (trim($this->ReadPropertyString('FritzHost')) !== '' || count(json_decode($this->ReadPropertyString('Whitelist'), true) ?: []) > 0);
    }

    /** Warnung ins Protokoll, einmal je Auftreten. */
    private function checkTargetNumbers(): void
    {
        $missing = $this->targetMissing();
        if ($missing && !$this->ReadAttributeBoolean('TargetWarned')) {
            $text = 'UNSICHER: Keine Garagen-Rufnummer eingetragen. Das Modul wertet Anrufe auf alle deine Rufnummern aus. Bitte im Formular unter "Anruf" eintragen.';
            $this->addLog('Sicherheit', $text);
            $this->LogMessage($text, KL_WARNING);
        }
        $this->WriteAttributeBoolean('TargetWarned', $missing);
    }

    // ------------------------------------------------------------------
    // Anruf ohne Bedingung
    // ------------------------------------------------------------------

    /** Ohne Bedingungsvariable öffnet nur, wer ausdrücklich dafür freigeschaltet ist. */
    private function mayOpenWithoutCondition(array $entry): bool
    {
        if (array_key_exists('NoCondition', $entry)) {
            return !empty($entry['NoCondition']);
        }
        // Einträge aus älteren Versionen gelten weiter, bis sie gekennzeichnet sind
        return !$this->ReadAttributeBoolean('ConditionMigrated');
    }

    /** Aktive Einträge, die allein über die Rufnummer öffnen (Name oder verdeckte Nummer). */
    private function unsafeCallers(): array
    {
        $names = [];
        foreach (json_decode($this->ReadPropertyString('Whitelist'), true) ?: [] as $row) {
            if (!empty($row['Active']) && (int) ($row['ConditionID'] ?? 0) <= 0 && $this->mayOpenWithoutCondition($row)) {
                $name = trim((string) ($row['Name'] ?? ''));
                $names[] = $name !== '' ? $name : $this->maskNumber($this->normalizeNumber((string) ($row['Number'] ?? '')));
            }
        }
        return $names;
    }

    /**
     * Einmalig nach dem Update: Bestehende Einträge ohne Bedingung behalten ihr Verhalten,
     * bekommen aber sichtbar den Haken "Ohne Bedingung öffnen (unsicher)".
     */
    private function migrateConditions(): bool
    {
        $unsafe = $this->unsafeCallers();
        $rows = json_decode($this->ReadPropertyString('Whitelist'), true) ?: [];
        $changed = false;
        foreach ($rows as $index => $row) {
            if (!array_key_exists('NoCondition', $row)) {
                $rows[$index]['NoCondition'] = (int) ($row['ConditionID'] ?? 0) <= 0;
                $changed = true;
            }
        }
        if ($changed) {
            IPS_SetProperty($this->InstanceID, 'Whitelist', json_encode($rows));
        }
        $this->WriteAttributeBoolean('ConditionMigrated', true);
        if (count($unsafe) > 0) {
            $text = 'UNSICHER: Öffnen per Anruf ohne Bedingung möglich für: ' . implode(', ', $unsafe) . '. Bitte im Formular unter "Anruf" eine Bedingung wählen.';
            $this->addLog('Sicherheit', $text);
            $this->LogMessage($text, KL_WARNING);
        }
        return $changed;
    }

    // ------------------------------------------------------------------
    // PIN für die Visualisierung
    // ------------------------------------------------------------------

    private function pinActive(): bool
    {
        return $this->ReadAttributeString('PinHash') !== '';
    }

    private function pinInfo(): string
    {
        return $this->pinActive()
            ? 'PIN ist gesetzt: Öffnen und Lüftung in der Visualisierung nur mit PIN.'
            : 'Keine PIN gesetzt: Jeder mit Zugriff auf die Visualisierung kann das Tor öffnen.';
    }

    private function setPin(string $pin): void
    {
        if (!preg_match('/^\d{4,12}$/D', $pin)) {
            $this->formMessage('Die PIN muss aus 4 bis 12 Ziffern bestehen. Empfohlen sind mindestens 6.');
            return;
        }
        $this->WriteAttributeString('PinHash', password_hash($pin, PASSWORD_DEFAULT));
        $this->WriteAttributeString('PinState', '{}');
        $this->UpdateFormField('NewPin', 'value', '');
        $this->UpdateFormField('PinInfo', 'caption', $this->pinInfo());
        $this->addLog('Formular', 'PIN für die Visualisierung gesetzt');
        $this->updateTile();
        $this->formMessage('PIN gespeichert. Eine bestehende PIN-Sperre ist aufgehoben.');
    }

    /** Öffnen oder Lüftung aus der Kachel, $value = {"c": Befehl, "p": PIN}. */
    private function openWithPin(string $value): void
    {
        $data = json_decode($value, true);
        $command = is_array($data) ? (int) ($data['c'] ?? 0) : 0;
        if (!in_array($command, [self::CMD_OPEN, self::CMD_VENT], true)) {
            return;
        }
        if ($this->pinActive()) {
            $error = $this->checkPin(is_scalar($data['p'] ?? null) ? (string) $data['p'] : '');
            if ($error !== null) {
                $this->tileNotice($error);
                return;
            }
        }
        $this->runCommand($command, 'Visualisierung');
    }

    /** Prüft die PIN, zählt Fehlversuche und sperrt. Liefert den Fehlertext oder null. */
    private function checkPin(string $pin): ?string
    {
        // Eigene Semaphore, damit Fehlversuche nie eine laufende Impulsfolge verzögern
        $semaphore = 'GAR_PIN_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 1000)) {
            return 'Bitte noch einmal versuchen';
        }
        try {
            $now = time();
            $state = json_decode($this->ReadAttributeString('PinState'), true) ?: [];
            if ($now - ($state['last'] ?? 0) > 86400) {
                $state = [];
            }
            $wait = ($state['until'] ?? 0) - $now;
            if ($wait > 0) {
                return 'PIN gesperrt, noch ' . (int) ceil($wait / 60) . ' min';
            }
            if (password_verify($pin, $this->ReadAttributeString('PinHash'))) {
                $this->WriteAttributeString('PinState', '{}');
                return null;
            }
            $fails = ($state['fails'] ?? 0) + 1;
            $level = $state['level'] ?? 0;
            $locked = $fails >= self::PIN_MAX_FAILS;
            $seconds = self::PIN_LOCK_STEPS[min($level, count(self::PIN_LOCK_STEPS) - 1)];
            $this->WriteAttributeString('PinState', json_encode([
                'fails' => $locked ? 0 : $fails,
                'level' => $locked ? $level + 1 : $level,
                'until' => $locked ? $now + $seconds : 0,
                'last'  => $now,
            ]));
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
        if (!$locked) {
            $this->addLog('Visualisierung', 'Falsche PIN (' . $fails . ' von ' . self::PIN_MAX_FAILS . ')');
            return 'PIN falsch';
        }
        $minutes = (int) ($seconds / 60);
        $this->addLog('Visualisierung', 'Falsche PIN, Öffnen in der Visualisierung für ' . $minutes . ' Minuten gesperrt');
        $this->notify('Garage: PIN gesperrt', self::PIN_MAX_FAILS . ' falsche PIN-Eingaben in der Visualisierung. Öffnen dort für ' . $minutes . ' Minuten gesperrt.', 'NotifySecondFactor', 1);
        return 'PIN gesperrt, noch ' . $minutes . ' min';
    }

    /** Kurzer Hinweis in der Kachel. */
    private function tileNotice(string $text): void
    {
        @$this->UpdateVisualizationValue(json_encode(['notice' => $text]));
    }

    // ------------------------------------------------------------------
    // Schutz der Formular-Aktionen
    // ------------------------------------------------------------------

    /** Zufälliger Schlüssel, den nur das Konfigurationsformular kennt. */
    private function formKey(): string
    {
        $key = $this->GetBuffer('FormKey');
        if ($key === '') {
            $key = bin2hex(random_bytes(16));
            $this->SetBuffer('FormKey', $key);
        }
        return $key;
    }

    /** Wert mit Schlüssel für Aufträge, die das Modul sich selbst im Hintergrund gibt. */
    private function keyed(string $value): string
    {
        return json_encode(['k' => $this->formKey(), 'v' => $value]);
    }

    /** Wert einer Formular-Aktion: {"k": Schlüssel, "v": Wert} oder direkt der Wert. */
    private function formValue($value)
    {
        $data = is_string($value) ? json_decode($value, true) : null;
        return is_array($data) ? ($data['v'] ?? '') : $value;
    }

    /** Alle Aktionen außer denen der Visualisierung sind nur mit dem Formularschlüssel erlaubt. */
    private function formAllowed($value): bool
    {
        $data = is_string($value) ? json_decode($value, true) : null;
        $key = $this->GetBuffer('FormKey');
        if ($key !== '' && is_array($data) && is_string($data['k'] ?? null) && hash_equals($key, $data['k'])) {
            return true;
        }
        $this->SendDebug('Formular', 'Aktion ohne gültigen Formularschlüssel abgelehnt', 0);
        $this->formMessage('Bitte das Formular schließen, neu öffnen und noch einmal versuchen.');
        return false;
    }

    private function logSize(): int
    {
        return min(500, max(5, $this->ReadPropertyInteger('LogSize')));
    }

    private function renderLog(): void
    {
        $log = array_slice($this->recentLog(json_decode($this->ReadAttributeString('Log'), true) ?: []), 0, $this->logSize());
        $html = '<table style="width:100%;border-collapse:collapse;font-size:0.9em">';
        $html .= '<tr><th style="text-align:left">Zeit</th><th style="text-align:left">Quelle</th><th style="text-align:left">Ereignis</th></tr>';
        foreach ($log as $row) {
            $html .= '<tr><td style="white-space:nowrap;padding-right:8px">' . date('d.m. H:i:s', $row['t']) . '</td>'
                . '<td style="padding-right:8px">' . htmlspecialchars($row['s']) . '</td>'
                . '<td>' . htmlspecialchars($row['m']) . '</td></tr>';
        }
        $html .= '</table>';
        $this->SetValue('EventLog', $html);
    }

    // ------------------------------------------------------------------
    // Kachel-Visualisierung (HTML-SDK)
    // ------------------------------------------------------------------

    public function GetVisualizationTile()
    {
        $initial = '<script>handleMessage(' . json_encode($this->tileData()) . ');</script>';
        return file_get_contents(__DIR__ . '/module.html') . $initial;
    }

    private function tileData(): string
    {
        $state = $this->state();
        return json_encode([
            'status'     => $state,
            'statusText' => self::STATE_NAMES[$state] ?? '?',
            'position'   => (int) round($this->currentPosition()),
            'safe'       => (bool) $this->GetValue('StateSafe'),
            'pin'        => $this->pinActive(),
            'call'       => (bool) $this->GetValue('CallControl'),
            'alexa'      => (bool) $this->GetValue('AlexaActive'),
            'callClose'  => (bool) $this->GetValue('CallCloseActive'),
            'ventPlan'   => (bool) $this->GetValue('VentPlanActive'),
            'humAuto'    => $this->humSensorsSet() ? (bool) $this->GetValue('HumAutoActive') : null,
            'lastCaller' => (string) $this->GetValue('LastCaller'),
            'nearby'     => $this->ReadPropertyBoolean('GeofenceEnabled') ? (bool) $this->GetValue('Nearby') : null,
            'contact'    => $this->sensorClosed(),
            'hint'       => $this->tileHint(),
            'climate'    => ($this->ReadPropertyInteger('HumInHumID') > 0) ? $this->climateText($this->climate()) : '',
        ]);
    }

    private function updateTile(): void
    {
        @$this->UpdateVisualizationValue($this->tileData());
    }

    // ------------------------------------------------------------------
    // Überwachung der FRITZ!Box-Verbindung
    // ------------------------------------------------------------------

    private function parentID(): int
    {
        return (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
    }

    private function checkConnection(): void
    {
        if (trim($this->ReadPropertyString('FritzHost')) === '') {
            $this->SetTimerInterval('ReconnectTimer', 0);
            return;
        }
        $parentID = $this->parentID();
        $ok = $parentID > 0 && IPS_InstanceExists($parentID) && IPS_GetInstance($parentID)['InstanceStatus'] === 102;
        $lost = $this->ReadAttributeBoolean('ConnectionLost');

        if (!$ok && !$lost) {
            $this->WriteAttributeBoolean('ConnectionLost', true);
            $this->addLog('Anrufmonitor', 'Verbindung zur FRITZ!Box verloren, neuer Versuch jede Minute');
            $this->notify('Garage: Anrufmonitor getrennt', 'Die Verbindung zur FRITZ!Box ist unterbrochen. Öffnen per Anruf funktioniert gerade nicht.', 'NotifyConnection', 1);
            $this->SetTimerInterval('ReconnectTimer', 60000);
        } elseif ($ok && $lost) {
            $this->WriteAttributeBoolean('ConnectionLost', false);
            $this->SetTimerInterval('ReconnectTimer', 0);
            $this->addLog('Anrufmonitor', 'Verbindung zur FRITZ!Box wiederhergestellt');
            $this->notify('Garage: Anrufmonitor verbunden', 'Die Verbindung zur FRITZ!Box steht wieder.', 'NotifyConnection');
        } elseif ($ok) {
            $this->SetTimerInterval('ReconnectTimer', 0);
        }
    }

    private function reconnect(): void
    {
        $parentID = $this->parentID();
        if ($parentID <= 0 || !IPS_InstanceExists($parentID)) {
            return;
        }
        if (IPS_GetInstance($parentID)['InstanceStatus'] === 102) {
            $this->checkConnection();
            return;
        }
        $this->SendDebug('Anrufmonitor', 'Neuer Verbindungsversuch', 0);
        @IPS_SetProperty($parentID, 'Host', trim($this->ReadPropertyString('FritzHost')));
        @IPS_SetProperty($parentID, 'Port', $this->ReadPropertyInteger('FritzPort'));
        @IPS_SetProperty($parentID, 'Open', true);
        @IPS_ApplyChanges($parentID);
    }

    // ------------------------------------------------------------------
    // Geofence-Webhook (EgiGeoZone o. Ä.)
    // ------------------------------------------------------------------

    private function hookPath(): string
    {
        return '/hook/garagentor_' . $this->InstanceID;
    }

    private function registerHook(string $hook): void
    {
        $ids = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($ids) === 0) {
            $this->LogMessage('Keine WebHook Control Instanz gefunden', KL_WARNING);
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
        foreach ($hooks as $index => $entry) {
            if ($entry['Hook'] === $hook) {
                if ((int) $entry['TargetID'] === $this->InstanceID) {
                    return;
                }
                $hooks[$index]['TargetID'] = $this->InstanceID;
                IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
                IPS_ApplyChanges($ids[0]);
                return;
            }
        }
        $hooks[] = ['Hook' => $hook, 'TargetID' => $this->InstanceID];
        IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($ids[0]);
    }

    /**
     * Empfängt Geofence-Meldungen. Abgesichert durch Basic-Auth (Pflicht), optionalen
     * geheimen Token, Sperre nach Fehlversuchen, Zonenfilter und Altersprüfung.
     */
    protected function ProcessHookData()
    {
        if (!$this->ReadPropertyBoolean('GeofenceEnabled')) {
            http_response_code(404);
            return;
        }
        $remote = $this->hookSender();

        // Sperre nach Fehlversuchen, je Absender
        if (($this->hookSenders()[$this->hookSenderKey($remote)]['until'] ?? 0) > time()) {
            http_response_code(429);
            echo 'Gesperrt';
            return;
        }

        $user = $this->ReadPropertyString('GeofenceUser');
        $pass = $this->ReadPropertyString('GeofencePassword');
        if ($user === '' || strlen($pass) < 12) {
            http_response_code(503);
            echo 'Webhook nicht konfiguriert';
            $this->LogMessage('Geofence-Webhook: Benutzer und Passwort (mind. 12 Zeichen) setzen', KL_WARNING);
            return;
        }
        if (!isset($_SERVER['PHP_AUTH_USER'])) {
            header('WWW-Authenticate: Basic realm="Garage"');
            http_response_code(401);
            return;
        }
        $authOk = hash_equals($user, (string) $_SERVER['PHP_AUTH_USER']) && hash_equals($pass, (string) ($_SERVER['PHP_AUTH_PW'] ?? ''));
        $token = $this->ReadPropertyString('GeofenceToken');
        if ($authOk && $token !== '') {
            $authOk = hash_equals($token, (string) ($_GET['token'] ?? ''));
        }
        if (!$authOk) {
            $this->hookFailed($remote);
            header('WWW-Authenticate: Basic realm="Garage"');
            http_response_code(401);
            return;
        }
        $this->hookSucceeded($remote);

        // Zonenfilter
        $zone = trim($this->ReadPropertyString('GeofenceZone'));
        $name = (string) ($_REQUEST['name'] ?? $_REQUEST['id'] ?? '');
        if ($zone !== '' && strcasecmp($zone, $name) !== 0) {
            http_response_code(200);
            echo 'Andere Zone ignoriert';
            return;
        }

        // Alte oder wiederholte Meldungen verwerfen
        $maxAge = $this->ReadPropertyInteger('GeofenceMaxAge');
        if ($maxAge > 0 && isset($_REQUEST['date'])) {
            $ts = strtotime((string) $_REQUEST['date']);
            if ($ts === false || abs(time() - $ts) > $maxAge) {
                http_response_code(400);
                echo 'Meldung zu alt';
                $this->addLog('Geofence', 'Meldung verworfen: Zeitstempel ungültig oder zu alt');
                return;
            }
        }

        $entry = strtolower((string) ($_REQUEST['entry'] ?? $_REQUEST['trigger'] ?? ''));
        if (in_array($entry, ['1', 'true', 'enter', 'entry', 'arrive'], true)) {
            $nearby = true;
        } elseif (in_array($entry, ['0', 'false', 'exit', 'leave'], true)) {
            $nearby = false;
        } else {
            http_response_code(400);
            echo 'Parameter entry fehlt';
            return;
        }

        $this->SetValue('Nearby', $nearby);
        $minutes = $this->ReadPropertyInteger('GeofenceTimeoutMin');
        $this->SetTimerInterval('NearbyTimer', ($nearby && $minutes > 0) ? $minutes * 60000 : 0);
        $this->addLog('Geofence', ($nearby ? 'Zone betreten' : 'Zone verlassen') . ($name !== '' ? ' (' . $name . ')' : ''));
        $this->updateTile();
        echo 'OK';
    }

    /**
     * Adresse des Absenders. Über Symcon Connect kommt die Anfrage vom eigenen Rechner, der
     * echte Absender steht dann als letzter Eintrag in X-Forwarded-For. Bei direkten
     * Zugriffen wird die Kopfzeile ignoriert, weil der Absender sie frei wählen kann.
     */
    private function hookSender(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded !== '' && preg_match('/^(::ffff:)?127\.|^::1$/i', $remote)) {
            $parts = explode(',', $forwarded);
            $last = trim((string) end($parts));
            return filter_var($last, FILTER_VALIDATE_IP) !== false ? $last : 'unbekannt';
        }
        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : 'unbekannt';
    }

    /** IPv6-Anschlüsse haben sehr viele Adressen, deshalb zählt dort das /64-Netz. */
    private function hookSenderKey(string $address): string
    {
        $binary = filter_var($address, FILTER_VALIDATE_IP) !== false ? inet_pton($address) : false;
        if ($binary === false) {
            return $address;
        }
        if (strlen($binary) === 16) {
            if (strpos($binary, str_repeat("\0", 10) . "\xff\xff") === 0) {
                return inet_ntop(substr($binary, 12)); // IPv4 in IPv6-Schreibweise
            }
            return inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return inet_ntop($binary);
    }

    /** Gespeicherte Absender mit Fehlversuchen, ohne abgelaufene Einträge. */
    private function hookSenders(): array
    {
        $now = time();
        $senders = [];
        foreach (json_decode($this->ReadAttributeString('HookSenders'), true) ?: [] as $key => $entry) {
            $entry['fails'] = array_values(array_filter($entry['fails'], function ($t) use ($now) {
                return $now - $t < self::HOOK_WINDOW;
            }));
            if (count($entry['fails']) > 0 || $entry['until'] > $now) {
                $senders[$key] = $entry;
            }
        }
        return $senders;
    }

    private function hookSucceeded(string $remote): void
    {
        $key = $this->hookSenderKey($remote);
        if (!isset($this->hookSenders()[$key])) {
            return;
        }
        $semaphore = 'GAR_HOOK_' . $this->InstanceID;
        $entered = IPS_SemaphoreEnter($semaphore, 1000);
        $senders = $this->hookSenders();
        unset($senders[$key]);
        $this->WriteAttributeString('HookSenders', json_encode($senders, JSON_FORCE_OBJECT));
        if ($entered) {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    private function hookFailed(string $remote): void
    {
        $now = time();
        $key = $this->hookSenderKey($remote);
        $semaphore = 'GAR_HOOK_' . $this->InstanceID;
        $entered = IPS_SemaphoreEnter($semaphore, 1000);
        $senders = $this->hookSenders();
        $entry = $senders[$key] ?? ['fails' => [], 'until' => 0];
        $isNew = !isset($senders[$key]);
        $wasFull = count($senders) >= self::HOOK_MAX_SENDERS;
        $entry['fails'][] = $now;
        $locked = count($entry['fails']) >= self::HOOK_MAX_FAILS;
        if ($locked) {
            $entry = ['fails' => [], 'until' => $now + self::HOOK_WINDOW];
        }
        unset($senders[$key]);
        $senders[$key] = $entry; // zuletzt aktive Absender stehen hinten
        while (count($senders) > self::HOOK_MAX_SENDERS) {
            // Zuerst den ältesten nicht gesperrten Absender verwerfen, sonst den ältesten
            $drop = array_key_first($senders);
            foreach ($senders as $candidate => $other) {
                if ($other['until'] <= $now && (string) $candidate !== $key) {
                    $drop = $candidate;
                    break;
                }
            }
            unset($senders[$drop]);
        }
        $this->WriteAttributeString('HookSenders', json_encode($senders, JSON_FORCE_OBJECT));
        if ($entered) {
            IPS_SemaphoreLeave($semaphore);
        }

        // Protokoll und Meldungen begrenzen, damit viele Absender sie nicht überfluten
        if ($isNew && !$wasFull) {
            $this->addLog('Geofence', 'Fehlgeschlagene Anmeldung von ' . $remote);
        }
        if ($locked) {
            if (!$wasFull) {
                $this->addLog('Geofence', 'Absender ' . $remote . ' nach ' . self::HOOK_MAX_FAILS . ' Fehlversuchen für 15 Minuten gesperrt');
            }
            if ($now - $this->ReadAttributeInteger('HookNotified') >= self::HOOK_WINDOW) {
                $this->WriteAttributeInteger('HookNotified', $now);
                $this->notify('Garage: Absender gesperrt', self::HOOK_MAX_FAILS . ' fehlgeschlagene Anmeldungen am Geofence-Webhook von ' . $remote . '. Dieser Absender ist für 15 Minuten gesperrt.', 'NotifySecondFactor', 1);
            }
        }
    }

    // ------------------------------------------------------------------
    // Alexa-Ansagen
    // ------------------------------------------------------------------

    private function alexaOnState(int $state): void
    {
        if (!$this->GetValue('AlexaActive')) {
            return;
        }
        switch ($state) {
            case self::ST_CLOSED:
                $this->SetTimerInterval('AlexaTimer', 0);
                $this->alexaAnnounce($this->alexaText('AlexaTextClosed'));
                return;
            case self::ST_OPEN:
            case self::ST_VENT:
                // Erinnerungen kommen über die Überwachung "Tor zu lange offen"
                $this->alexaAnnounce($this->alexaText($state === self::ST_OPEN ? 'AlexaTextOpen' : 'AlexaTextVent'));
                return;
            case self::ST_CLOSING:
                $this->SetTimerInterval('AlexaTimer', 0);
                return;
        }
    }

    private function onAlexaTimer(): void
    {
        $state = $this->state();
        if ($state === self::ST_CLOSED || $state === self::ST_CLOSING) {
            $this->SetTimerInterval('AlexaTimer', 0);
            return;
        }
        $done = $this->ReadAttributeInteger('AlexaRepeats') + 1;
        $this->WriteAttributeInteger('AlexaRepeats', $done);
        $this->alexaAnnounce($this->alexaText('AlexaTextRepeat'));
        if ($done >= $this->ReadPropertyInteger('AlexaRepeatCount')) {
            $this->SetTimerInterval('AlexaTimer', 0);
        }
    }

    /** Text mit Platzhaltern {minuten} und {status} */
    private function alexaText(string $property): string
    {
        $since = $this->ReadAttributeFloat('OpenSince');
        $minutes = $since > 0 ? (int) round((microtime(true) - $since) / 60) : 0;
        return str_replace(['{minuten}', '{status}'], [(string) $minutes, self::STATE_NAMES[$this->state()] ?? ''], trim($this->ReadPropertyString($property)));
    }

    private function alexaAnnounce(string $text, bool $ignoreQuiet = false): void
    {
        if ($text === '') {
            return; // leerer Text = keine Ansage für diese Position
        }
        if (!$ignoreQuiet && $this->inTimeWindow($this->ReadPropertyString('AlexaQuietFrom'), $this->ReadPropertyString('AlexaQuietTo'), false)) {
            $this->SendDebug('Alexa', 'Ruhezeit, keine Ansage: ' . $text, 0);
            return;
        }
        $this->addLog('Alexa', $text);
        IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', \'AlexaSay\', ' . var_export($this->keyed($text), true) . ');');
    }

    private function alexaDeliver(string $text): void
    {
        $mode = $this->ReadPropertyInteger('AlexaMode');
        $globalVolume = $this->ReadPropertyInteger('AlexaVolume');
        $restore = [];
        foreach (json_decode($this->ReadPropertyString('AlexaDevices'), true) ?: [] as $row) {
            $id = (int) ($row['InstanceID'] ?? 0);
            if ($id <= 0 || !IPS_InstanceExists($id)) {
                continue;
            }
            if (!function_exists('EchoRemote_TextToSpeech')) {
                $this->LogMessage('Echo Remote Modul nicht installiert', KL_WARNING);
                break;
            }
            try {
                // Lautstärke: pro Gerät (Spalte) oder global, 0 = nicht verändern
                $volume = (int) ($row['Volume'] ?? 0);
                if ($volume <= 0) {
                    $volume = $globalVolume;
                }
                if ($volume > 0 && function_exists('EchoRemote_SetVolume')) {
                    $old = $this->echoVolume($id);
                    if ($old !== null && $old !== $volume && $this->ReadPropertyBoolean('AlexaRestoreVolume')) {
                        $restore[$id] = $old;
                    }
                    @EchoRemote_SetVolume($id, min(100, $volume));
                }
                if ($mode === 1 && function_exists('EchoRemote_Announcement')) {
                    @EchoRemote_Announcement($id, $text);
                } else {
                    @EchoRemote_TextToSpeech($id, $text);
                }
            } catch (\Throwable $e) {
                $this->SendDebug('Alexa', $e->getMessage(), 0);
            }
        }
        if (count($restore) > 0) {
            // Läuft im Hintergrund: warten, bis die Ansage gesprochen ist, dann zurückstellen
            IPS_Sleep((int) min(30000, 3000 + mb_strlen($text) * 90));
            foreach ($restore as $id => $old) {
                @EchoRemote_SetVolume($id, $old);
            }
        }
        $scriptID = $this->ReadPropertyInteger('AlexaScriptID');
        if ($scriptID > 0 && IPS_ScriptExists($scriptID)) {
            IPS_RunScriptEx($scriptID, ['TEXT' => $text, 'GARAGE' => $this->InstanceID]);
        }
    }

    /** Aktuelle Lautstärke eines Echo-Remote-Geräts (Variable mit Ident EchoVolume), sonst null. */
    private function echoVolume(int $instanceID): ?int
    {
        $varID = @IPS_GetObjectIDByIdent('EchoVolume', $instanceID);
        if ($varID === false || !IPS_VariableExists((int) $varID)) {
            return null;
        }
        return (int) GetValue((int) $varID);
    }

    // ------------------------------------------------------------------
    // Lüftungs-Wochenplan
    // ------------------------------------------------------------------

    private function ventSchedule(): array
    {
        $rows = [];
        foreach (json_decode($this->ReadPropertyString('VentSchedule'), true) ?: [] as $index => $row) {
            if (!empty($row['Active']) && $this->parseTime((string) ($row['Start'] ?? '')) !== null && (int) ($row['Duration'] ?? 0) > 0) {
                $row['_key'] = (string) $index;
                $rows[] = $row;
            }
        }
        return $rows;
    }

    private function onScheduleTimer(): void
    {
        $this->humWatch();
        $this->humWindowStart();
        if (!$this->GetValue('VentPlanActive')) {
            return;
        }
        $days = self::WEEKDAYS;
        $today = date('Y-m-d');
        $dayKey = $days[(int) date('N') - 1];
        $nowMin = (int) date('G') * 60 + (int) date('i');
        $done = json_decode($this->ReadAttributeString('ScheduleDone'), true) ?: [];

        foreach ($this->ventSchedule() as $row) {
            if (empty($row[$dayKey])) {
                continue;
            }
            $start = $this->parseTime((string) $row['Start']);
            // Fenster von 3 Minuten, damit ein verspäteter Timer keinen Termin verpasst
            if ($nowMin < $start || $nowMin > $start + 2 || ($done[$row['_key']] ?? '') === $today) {
                continue;
            }
            if ($nowMin < $start + 2 && $this->state() === self::ST_CLOSED && microtime(true) - $this->ReadAttributeFloat('MotionStart') < self::AUTO_REST) {
                continue; // gerade erst zu: im Startfenster gleich noch einmal prüfen
            }
            $done[$row['_key']] = $today;
            $this->WriteAttributeString('ScheduleDone', json_encode($done));
            $minutes = (int) $row['Duration'];

            if ($this->state() !== self::ST_CLOSED || $this->bottomClosed() === false) {
                $this->addLog('Wochenplan', 'Lüftung ' . $row['Start'] . ' übersprungen: Tor ist ' . ($this->state() === self::ST_CLOSED ? 'nicht ganz zu' : self::STATE_NAMES[$this->state()]));
                continue;
            }
            $blocked = $this->autoVentBlocked();
            if ($blocked !== null) {
                $this->addLog('Wochenplan', 'Lüftung ' . $row['Start'] . ' übersprungen: ' . $blocked);
                continue;
            }
            if ($this->ReadPropertyBoolean('HumControl')) {
                $climate = $this->climate();
                $reason = $this->humStartBlocked($climate);
                if ($reason !== null) {
                    $this->addLog('Wochenplan', 'Lüftung ' . $row['Start'] . ' übersprungen: ' . $reason . ' (' . $this->climateText($climate) . ')');
                    continue;
                }
                $this->addLog('Wochenplan', 'Feuchte passt: ' . $this->climateText($climate));
            }
            $this->addLog('Wochenplan', 'Lüftung für ' . ($this->ReadPropertyBoolean('HumControl') ? 'höchstens ' : '') . $minutes . ' Minuten (' . $row['Start'] . ')');
            if (!$this->runCommand(self::CMD_VENT, 'Wochenplan', false, $minutes)) {
                continue; // Grund steht im Protokoll
            }
            $this->notify('Garage lüftet', 'Wochenplan: Tor fährt für ' . $minutes . ' Minuten in Lüftungsposition.', 'NotifyVentPlan');
        }
    }

    /** Liefert Innen- und Außenwerte (null, wenn nicht eingestellt oder nicht vorhanden). */
    private function climate(): array
    {
        $read = function (string $prop): ?float {
            $id = $this->ReadPropertyInteger($prop);
            return ($id > 0 && IPS_VariableExists($id)) ? (float) GetValue($id) : null;
        };
        $c = ['inT' => $read('HumInTempID'), 'inH' => $read('HumInHumID'), 'outT' => $read('HumOutTempID'), 'outH' => $read('HumOutHumID')];
        $c['inA'] = ($c['inT'] !== null && $c['inH'] !== null) ? self::absHumidity($c['inT'], $c['inH']) : null;
        $c['outA'] = ($c['outT'] !== null && $c['outH'] !== null) ? self::absHumidity($c['outT'], $c['outH']) : null;
        return $c;
    }

    /** Absolute Feuchte in g/m³ (Magnus-Formel). */
    private static function absHumidity(float $temp, float $rh): float
    {
        $sat = 6.112 * exp(17.62 * $temp / (243.12 + $temp));
        return 216.7 * ($rh / 100 * $sat) / (273.15 + $temp);
    }

    private function climateText(array $c): string
    {
        $f = fn(?float $v, int $d) => $v === null ? '–' : number_format($v, $d, ',', '');
        $text = 'innen ' . $f($c['inT'], 1) . ' °C, ' . $f($c['inH'], 0) . ' %, ' . $f($c['inA'], 1) . ' g/m³';
        if ($c['outA'] !== null) {
            $text .= ' · außen ' . $f($c['outT'], 1) . ' °C, ' . $f($c['outH'], 0) . ' %, ' . $f($c['outA'], 1) . ' g/m³';
        }
        return $text;
    }

    /** Grund, warum nicht gelüftet werden soll, oder null. */
    private function humStartBlocked(array $c): ?string
    {
        if ($c['inT'] === null || $c['inH'] === null) {
            return 'Innensensor fehlt';
        }
        if ($c['inH'] < $this->ReadPropertyFloat('HumStart')) {
            return 'Feuchte innen unter ' . $this->ReadPropertyFloat('HumStart') . ' %';
        }
        if ($c['inT'] < $this->ReadPropertyFloat('HumTempMin')) {
            return 'zu kalt innen';
        }
        if ($c['outA'] !== null && $c['outA'] > $c['inA'] - $this->ReadPropertyFloat('HumAbsDiff')) {
            return 'Außenluft nicht trockener genug';
        }
        return null;
    }

    /** Während einer Plan-Lüftung: früher schließen, wenn Ziel erreicht oder es zu kalt wird. */
    private function humWatch(): void
    {
        $auto = $this->ReadAttributeBoolean('VentByAuto');
        if ((!$this->ReadPropertyBoolean('HumControl') && !$auto) || $this->ReadAttributeFloat('VentCloseAt') <= 0 || $this->state() !== self::ST_VENT
            || $this->ReadAttributeBoolean('VentCloseWarned')) {
            return;
        }
        $c = $this->climate();
        if ($c['inT'] === null || $c['inH'] === null) {
            return;
        }
        $reason = null;
        if ($c['inT'] < $this->ReadPropertyFloat('HumTempMin')) {
            $reason = 'Mindesttemperatur unterschritten';
        } elseif (microtime(true) - $this->ReadAttributeFloat('PlanVentStart') >= $this->ReadPropertyInteger('HumMinVentMin') * 60) {
            if ($c['inH'] <= $this->ReadPropertyFloat('HumTarget')) {
                $reason = 'Zielfeuchte erreicht';
            } elseif ($c['outA'] !== null && $c['outA'] > $c['inA'] - $this->ReadPropertyFloat('HumAbsDiff') / 2) {
                $reason = 'Außenluft nicht mehr trockener';
            }
        }
        if ($reason === null) {
            return;
        }
        $source = $auto ? 'Feuchte-Automatik' : 'Wochenplan';
        $this->addLog($source, 'Lüftung beenden: ' . $reason . ' (' . $this->climateText($c) . ')');
        $this->ventCloseStep($reason);
    }

    private function onVentCloseTimer(): void
    {
        $this->SetTimerInterval('VentCloseTimer', 0);
        if ($this->ReadAttributeFloat('VentCloseAt') <= 0) {
            return;
        }
        $this->ventCloseStep($this->ReadAttributeBoolean('VentCloseWarned') ? '' : 'Lüftungszeit vorbei');
    }

    /**
     * Automatisches Schließen nach einer Plan- oder Automatik-Lüftung, abgesichert:
     * 1. nur aus der Lüftungsposition, 2. nicht, solange jemand in der Nähe ist (Geofence),
     * 3. erst Vorwarnung (Push + Alexa), dann nach der Wartezeit schließen.
     * Jede Bedienung über Symcon in dieser Zeit bricht das Schließen ab.
     */
    private function ventCloseStep(string $reason): void
    {
        $source = $this->ReadAttributeBoolean('VentByAuto') ? 'Feuchte-Automatik' : 'Wochenplan';
        if ($this->state() !== self::ST_VENT) {
            $this->addLog($source, 'Schließen übersprungen: Tor ist ' . self::STATE_NAMES[$this->state()]);
            $this->endVentClose();
            return;
        }
        if (!$this->ReadPropertyBoolean('VentAutoClose')) {
            $this->addLog($source, 'Lüftung vorbei, automatisches Schließen ist ausgeschaltet');
            $this->notify('Garage lüftet noch', $source . ': ' . ($reason ?: 'Lüftung vorbei') . '. Bitte Tor schließen.', 'NotifyVentPlan', 1);
            $this->endVentClose();
            return;
        }
        $block = $this->ventCloseBlocked();
        if ($block !== null) {
            // Im Zweifel nicht schließen: Tor bleibt in Lüftung, Meldung an dich
            $this->addLog($source, 'Nicht automatisch geschlossen: ' . $block);
            $this->notify('Lüftung beendet, Tor bleibt offen', $source . ': nicht automatisch geschlossen, weil ' . $block . '. Bitte selbst schließen.', 'NotifyVentPlan', 1);
            $this->endVentClose();
            return;
        }
        $warn = max(0, $this->ReadPropertyInteger('VentWarnSec'));
        if ($warn > 0 && !$this->ReadAttributeBoolean('VentCloseWarned')) {
            if (!$this->lock()) {
                $this->SetTimerInterval('VentCloseTimer', 5000);
                return;
            }
            try {
                if ($this->autoCloseBlocked() !== null) {
                    return; // genau jetzt hat jemand das Tor bedient
                }
                $this->WriteAttributeBoolean('VentCloseWarned', true);
                $this->WriteAttributeFloat('VentCloseAt', microtime(true) + $warn);
                $this->SetTimerInterval('VentCloseTimer', $warn * 1000);
            } finally {
                $this->unlock();
            }
            $this->addLog($source, 'Vorwarnung: Tor schließt in ' . $warn . ' Sekunden' . ($reason !== '' ? ' (' . $reason . ')' : ''));
            $this->notify('Garage schließt gleich', $source . ': Tor schließt in ' . $warn . ' Sekunden. Abbrechen: in der Kachel Stopp drücken.', 'NotifyVentPlan', 1);
            if ($this->GetValue('AlexaActive')) {
                $this->alexaAnnounce($this->ReadPropertyString('VentWarnText'), true);
            }
            return;
        }
        $this->WriteAttributeFloat('LastAutoVentEnd', microtime(true));
        if (!$this->runCommand(self::CMD_CLOSE, $source)) {
            if ($this->ReadAttributeFloat('VentCloseAt') > 0) {
                // Nicht von Hand bedient, aber auch nicht geschlossen: melden statt still offen bleiben
                $this->endVentClose();
                $this->notify('Lüftung beendet, Tor bleibt offen', $source . ': nicht automatisch geschlossen. Bitte selbst schließen.', 'NotifyVentPlan', 1);
            }
            return;
        }
        $this->notify('Garage schließt', $source . ': Tor wird geschlossen.', 'NotifyVentPlan');
    }

    /** Grund, warum nicht automatisch geschlossen werden darf, oder null. */
    private function ventCloseBlocked(): ?string
    {
        if ($this->powerLocked()) {
            return 'es einen Stromausfall gegeben haben könnte und der Antrieb dann vielleicht auffährt statt zu';
        }
        foreach (['SensorUnreachID', 'SensorBottomUnreachID'] as $property) {
            if ($this->contactFlag($property)) {
                return 'der Torkontakt nicht erreichbar ist';
            }
        }
        if (($this->ReadAttributeBoolean('StandContact') && !$this->sensorClosed()) || $this->GetBuffer('Settling') === '1') {
            return 'der Kontakt nicht mehr „zu“ meldet und das Tor vielleicht gerade auffährt';
        }
        if ($this->ReadPropertyBoolean('VentNoCloseNearby') && $this->ReadPropertyBoolean('GeofenceEnabled') && $this->GetValue('Nearby')) {
            return 'jemand in der Nähe ist (Geofence)';
        }
        $id = $this->ReadPropertyInteger('VentCloseBlockID');
        if ($id > 0 && IPS_VariableExists($id) && GetValue($id)) {
            return 'die Sperrvariable aktiv ist';
        }
        if ($id > 0 && !IPS_VariableExists($id)) {
            return 'die Sperrvariable fehlt';
        }
        return null;
    }

    private function endVentClose(): void
    {
        $this->WriteAttributeFloat('VentCloseAt', 0.0);
        $this->SetTimerInterval('VentCloseTimer', 0);
        $this->WriteAttributeBoolean('VentCloseWarned', false);
    }

    private function humSensorsSet(): bool
    {
        return $this->ReadPropertyInteger('HumInTempID') > 0 && $this->ReadPropertyInteger('HumInHumID') > 0;
    }

    private function updateVentTimers(): void
    {
        $auto = $this->GetValue('HumAutoActive') && $this->humSensorsSet();
        $this->SetTimerInterval('ScheduleTimer', (count($this->ventSchedule()) > 0 || $auto) ? 30000 : 0);
        $this->SetTimerInterval('HumAutoTimer', $auto ? max(5, $this->ReadPropertyInteger('HumAutoInterval')) * 60000 : 0);
    }

    /** Gültige Zeilen der Zeitliste für die Feuchte-Automatik. */
    private function humAutoTimes(): array
    {
        $rows = [];
        foreach (json_decode($this->ReadPropertyString('HumAutoTimes'), true) ?: [] as $row) {
            if (is_array($row) && !empty($row['Active']) && $this->humRowValid($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    private function humRowValid(array $row): bool
    {
        $days = array_filter(self::WEEKDAYS, function ($day) use ($row) {
            return !empty($row[$day]);
        });
        return count($days) > 0 && $this->parseTime((string) ($row['From'] ?? '')) !== null && $this->parseTime((string) ($row['To'] ?? '')) !== null;
    }

    /**
     * Darf die Feuchte-Automatik jetzt starten? Nur innerhalb einer Zeile. Ohne gültige Zeile nie.
     * Ein Zeitraum über Mitternacht gehört zu dem Tag, an dem er beginnt. Gleiche Zeiten = ganzer Tag.
     */
    private function humAutoAllowed(): bool
    {
        $today = (int) date('N') - 1;
        $yesterday = ($today + 6) % 7;
        $now = (int) date('G') * 60 + (int) date('i');
        foreach ($this->humAutoTimes() as $row) {
            $from = $this->parseTime((string) $row['From']) % 1440;
            $to = $this->parseTime((string) $row['To']);
            $onToday = !empty($row[self::WEEKDAYS[$today]]);
            if ($from === $to || ($from === 0 && $to === 1440)) {
                $allowed = $onToday;
            } elseif ($from < $to) {
                $allowed = $onToday && $now >= $from && $now < $to;
            } else {
                $allowed = ($onToday && $now >= $from) || (!empty($row[self::WEEKDAYS[$yesterday]]) && $now < $to);
            }
            if ($allowed) {
                return true;
            }
        }
        return false;
    }

    /** Zu Beginn eines Zeitraums gleich prüfen, sonst könnte ein kurzer Zeitraum zwischen zwei Prüfungen liegen. */
    private function humWindowStart(): void
    {
        if (!$this->GetValue('HumAutoActive')) {
            return;
        }
        $before = $this->GetBuffer('HumWindow');
        $now = $this->humAutoAllowed() ? '1' : '0';
        $this->SetBuffer('HumWindow', $now);
        if ($before === '0' && $now === '1') {
            $this->onHumAutoTimer();
        }
    }

    /** Hinweis auf unvollständige Zeilen, höchstens einmal je Stand der Liste. */
    private function checkHumTimes(): void
    {
        $list = $this->ReadPropertyString('HumAutoTimes');
        if ($this->GetBuffer('HumTimesChecked') === md5($list)) {
            return;
        }
        $this->SetBuffer('HumTimesChecked', md5($list));
        foreach (json_decode($list, true) ?: [] as $index => $row) {
            if (!empty($row['Active']) && !$this->humRowValid($row)) {
                $this->addLog('Feuchte-Automatik', 'Zeile ' . ($index + 1) . ' der Zeiten wird ignoriert: Wochentag oder Uhrzeit (HH:MM) fehlt');
            }
        }
    }

    /** Einmalig: das frühere einzelne Zeitfenster als erste Zeile übernehmen. */
    private function migrateHumTimes(): bool
    {
        $this->WriteAttributeBoolean('HumTimesMigrated', true);
        if (count(json_decode($this->ReadPropertyString('HumAutoTimes'), true) ?: []) > 0) {
            return false;
        }
        $from = trim($this->ReadPropertyString('HumAutoFrom'));
        $to = trim($this->ReadPropertyString('HumAutoTo'));
        if ($this->parseTime($from) === null || $this->parseTime($to) === null || $this->parseTime($from) === $this->parseTime($to)) {
            $from = '00:00'; // bisher: leer, ungültig oder gleich = immer
            $to = '24:00';
        }
        $row = ['Active' => true];
        foreach (self::WEEKDAYS as $day) {
            $row[$day] = true;
        }
        IPS_SetProperty($this->InstanceID, 'HumAutoTimes', json_encode([$row + ['From' => $from, 'To' => $to]]));
        $this->addLog('Modul', 'Feuchte-Automatik: bisheriges Zeitfenster ' . $from . ' bis ' . $to . ' in die Zeitliste übernommen');
        return true;
    }

    /** Feuchte-Automatik: lüftet ohne feste Termine, wenn die Werte passen. Nur aus "zu". */
    private function onHumAutoTimer(): void
    {
        if (!$this->GetValue('HumAutoActive') || !$this->humSensorsSet()) {
            return;
        }
        if ($this->autoVentBlocked() !== null || $this->ReadAttributeFloat('VentCloseAt') > 0) {
            return; // nur aus geschlossenem Tor, kein Eintrag nötig
        }
        if (!$this->humAutoAllowed()) {
            return;
        }
        $pause = $this->ReadPropertyInteger('HumAutoPauseMin') * 60;
        if (microtime(true) - $this->ReadAttributeFloat('LastAutoVentEnd') < $pause) {
            return;
        }
        $climate = $this->climate();
        if ($this->humStartBlocked($climate) !== null) {
            $this->SendDebug('Feuchte-Automatik', 'kein Lüften: ' . $this->humStartBlocked($climate), 0);
            return;
        }
        $minutes = max(1, $this->ReadPropertyInteger('HumAutoMaxMin'));
        $this->addLog('Feuchte-Automatik', 'Lüftung für höchstens ' . $minutes . ' Minuten (' . $this->climateText($climate) . ')');
        if (!$this->runCommand(self::CMD_VENT, 'Feuchte-Automatik', false, $minutes)) {
            return; // Grund steht im Protokoll
        }
        $this->notify('Garage lüftet', 'Feuchte-Automatik: Tor fährt für höchstens ' . $minutes . ' Minuten in Lüftungsposition.', 'NotifyVentPlan');
    }

    /** Nach Neustart: geplantes Schließen aus der Lüftung fortsetzen. */
    private function resumeVentClose(): void
    {
        $at = $this->ReadAttributeFloat('VentCloseAt');
        if ($at <= 0) {
            $this->SetTimerInterval('VentCloseTimer', 0);
            return;
        }
        if ($this->state() !== self::ST_VENT && !$this->sequenceActive()) {
            $this->WriteAttributeFloat('VentCloseAt', 0.0);
            $this->SetTimerInterval('VentCloseTimer', 0);
            return;
        }
        // Die Vorwarnung könnte vor dem Neustart gewesen sein: lieber noch einmal warnen
        $this->WriteAttributeBoolean('VentCloseWarned', false);
        $this->SetTimerInterval('VentCloseTimer', (int) max(5000, ($at - microtime(true)) * 1000));
    }

    // ------------------------------------------------------------------
    // Überwachung der Kontakte und Schutz nach Stromausfall
    // ------------------------------------------------------------------

    /** Variablen, die nur überwacht werden (Kontakte, Aktor, Strommeldung). */
    private function watchedVariables(): array
    {
        $ids = [];
        foreach (['SensorLowBatID', 'SensorUnreachID', 'SensorBottomLowBatID', 'SensorBottomUnreachID', 'UnreachID', 'PowerVarID'] as $property) {
            $ids[] = $this->ReadPropertyInteger($property);
        }
        $ids[] = $this->actorStateID();
        return array_values(array_unique(array_filter($ids, function ($id) {
            return $id > 0 && $id !== $this->ReadPropertyInteger('SensorID') && $id !== $this->ReadPropertyInteger('SensorBottomID') && IPS_VariableExists($id);
        })));
    }

    private function actorStateID(): int
    {
        $actorID = $this->ReadPropertyInteger('ActorID');
        return $actorID > 0 && IPS_InstanceExists($actorID) ? (int) @IPS_GetObjectIDByIdent('STATE', $actorID) : 0;
    }

    private function onWatched(int $variableID, $value, bool $changed): void
    {
        if ($changed && $variableID === $this->ReadPropertyInteger('UnreachID') && $value) {
            $this->setPowerLock('der Aktor war nicht erreichbar');
        }
        if ($changed && $variableID === $this->ReadPropertyInteger('PowerVarID') && $this->powerVarActive()) {
            $this->setPowerLock('die gewählte Variable meldet einen Stromausfall');
        }
        if ($variableID === $this->actorStateID()) {
            $this->onActorState((bool) $value);
        }
        $this->checkContacts();
    }

    /**
     * Bekommt der Aktor wieder Strom, sendet er von selbst seinen Status (aus). Eine solche Meldung ohne
     * eigenen Impuls ist das beste Zeichen, dass die Garage ohne Strom war.
     */
    private function onActorState(bool $on): void
    {
        $now = microtime(true);
        $own = abs($now - $this->ReadAttributeFloat('LastImpulse')) < self::ACTOR_ECHO;
        if (!$this->ReadPropertyBoolean('PowerActorSignal') || $own) {
            return;
        }
        if ($on) {
            // Jemand anderes hat den Aktor geschaltet (Zentrale, Taste am Gerät): kein Stromausfall
            $this->WriteAttributeFloat('ActorForeignAt', $now);
            $this->addLog('Aktor', 'Impuls kam nicht vom Modul, der Torstatus kann falsch sein');
            return;
        }
        if (abs($now - $this->ReadAttributeFloat('ActorForeignAt')) < self::ACTOR_ECHO || abs($now - $this->ReadAttributeFloat('KernelAt')) < self::ACTOR_STARTUP) {
            return; // Ende eines fremden Impulses, oder Symcon liest nach dem Start alle Werte neu ein
        }
        $this->setPowerLock('der Aktor hat sich ohne Impuls gemeldet, wie nach der Rückkehr des Stroms');
    }

    private function powerVarActive(): bool
    {
        $id = $this->ReadPropertyInteger('PowerVarID');
        return $id > 0 && IPS_VariableExists($id) && ((bool) GetValue($id)) !== $this->ReadPropertyBoolean('PowerVarInvert');
    }

    /** Verdacht auf Stromausfall: Lüftung sperren, bis das Tor einmal ganz auf und ganz zu war. */
    private function setPowerLock(string $reason): void
    {
        if (!$this->ReadPropertyBoolean('PowerGuard')) {
            return;
        }
        $known = $this->ReadAttributeInteger('PowerLock') !== self::POWER_OK;
        $this->WriteAttributeInteger('PowerLock', self::POWER_NEED_OPEN);
        $this->WriteAttributeString('PowerReason', $reason);
        $this->addLog('Stromausfall', 'Verdacht auf Stromausfall: ' . $reason . '. Lüftung gesperrt, bis das Tor einmal ganz auf und ganz zu gefahren ist');
        if (!$known) {
            $this->WriteAttributeBoolean('PowerNotify', true);
            $this->SetTimerInterval('PowerTimer', 60000);
        }
        $this->UpdateFormField('PowerInfo', 'caption', $this->powerInfo());
        $this->updateTile();
    }

    private function onPowerTimer(): void
    {
        $this->SetTimerInterval('PowerTimer', 0);
        if (!$this->ReadAttributeBoolean('PowerNotify') || !$this->powerLocked()) {
            return;
        }
        $this->WriteAttributeBoolean('PowerNotify', false);
        $this->notify('Garage: Stromausfall?', 'Verdacht auf Stromausfall: ' . $this->ReadAttributeString('PowerReason') . '. Die Lüftung ist gesperrt. Bitte das Tor vor Ort einmal ganz öffnen und ganz schließen, über Kachel, Taster oder Homematic-Handsender.', 'NotifyFault', 1);
    }

    private function clearPowerLock(string $source, string $message): void
    {
        if ($this->ReadAttributeInteger('PowerLock') === self::POWER_OK) {
            return;
        }
        $this->WriteAttributeInteger('PowerLock', self::POWER_OK);
        $this->WriteAttributeString('PowerReason', '');
        $this->WriteAttributeBoolean('PowerNotify', false);
        $this->SetTimerInterval('PowerTimer', 0);
        $this->addLog($source, $message);
        $this->UpdateFormField('PowerInfo', 'caption', $this->powerInfo());
        $this->updateTile();
    }

    private function powerLocked(): bool
    {
        return $this->ReadPropertyBoolean('PowerGuard') && $this->ReadAttributeInteger('PowerLock') !== self::POWER_OK;
    }

    private function powerText(): string
    {
        return $this->ReadAttributeInteger('PowerLock') === self::POWER_NEED_CLOSE
            ? 'Verdacht auf Stromausfall, Tor noch einmal ganz schließen'
            : 'Verdacht auf Stromausfall, Tor erst ganz öffnen und dann ganz schließen';
    }

    private function powerInfo(): string
    {
        if (!$this->ReadPropertyBoolean('PowerGuard')) {
            return 'Schutz nach Stromausfall: ausgeschaltet';
        }
        return $this->powerLocked()
            ? 'Schutz nach Stromausfall: Lüftung gesperrt (' . $this->ReadAttributeString('PowerReason') . '). ' . $this->powerText() . '.'
            : 'Schutz nach Stromausfall: aktiv, kein Verdacht';
    }

    /** Erster Schritt der Freigabe: Das Modul hat das Tor bis zum Ende der Laufzeit aufgefahren. */
    private function powerOpened(): void
    {
        if ($this->ReadAttributeInteger('PowerLock') === self::POWER_NEED_OPEN && !$this->ReadAttributeBoolean('External')) {
            $this->WriteAttributeInteger('PowerLock', self::POWER_NEED_CLOSE);
            $this->addLog('Stromausfall', 'Tor ist ganz aufgefahren, jetzt noch einmal ganz schließen');
            $this->UpdateFormField('PowerInfo', 'caption', $this->powerInfo());
        }
    }

    /**
     * Zweiter Schritt: volle Fahrt von "offen" bis "zu", vom Kontakt bestätigt. Der Kontakt muss etwa zur
     * gewohnten Zeit umschalten, sonst war das Tor nicht ganz offen oder der Antrieb fuhr anders.
     */
    private function powerClosed(): void
    {
        $at = $this->ReadAttributeFloat('MarkAt');
        if ($this->ReadAttributeInteger('PowerLock') !== self::POWER_NEED_CLOSE || $this->ReadAttributeString('MarkRun') !== 'down' || $at <= 0) {
            return;
        }
        $ms = ($at - $this->ReadAttributeFloat('LastImpulse')) * 1000;
        $known = $this->markMs('MarkDown');
        if ($known > 0 && abs($ms - $known) > 0.25 * $known) {
            $this->WriteAttributeInteger('PowerLock', self::POWER_NEED_OPEN);
            $this->addLog('Stromausfall', 'Fahrzeit bis zum Kontakt passt nicht (' . round($ms / 1000, 1) . ' s statt ' . round($known / 1000, 1) . ' s): Lüftung bleibt gesperrt, bitte noch einmal ganz öffnen und schließen');
            $this->notify('Garage: Lüftung bleibt gesperrt', 'Die Fahrzeit beim Schließen passt nicht zur gewohnten Zeit. Bitte das Tor vor Ort noch einmal ganz öffnen und ganz schließen.', 'NotifyFault', 1);
            $this->UpdateFormField('PowerInfo', 'caption', $this->powerInfo());
            return;
        }
        $this->clearPowerLock('Stromausfall', 'Tor war einmal ganz auf und ganz zu: Lüftung wieder frei');
        $this->notify('Garage: Lüftung wieder frei', 'Das Tor ist einmal ganz auf und ganz zu gefahren. Lüftung, Wochenplan und Feuchte-Automatik sind wieder frei.', 'NotifyFault');
    }

    /** Meldet die gewählte Wartungsvariable eine Störung? Eine fehlende Variable zählt als Störung. */
    private function contactFlag(string $property): bool
    {
        $id = $this->ReadPropertyInteger($property);
        return $id > 0 && $this->contactUsed($property) && (!IPS_VariableExists($id) || (bool) GetValue($id));
    }

    private function contactUsed(string $property): bool
    {
        return strpos($property, 'SensorBottom') !== 0 || $this->ReadPropertyInteger('SensorBottomID') > 0;
    }

    /** Störung der Torkontakte als Text, leer = alles in Ordnung. */
    private function contactFault(): string
    {
        $texts = [
            'SensorUnreachID'       => 'Torkontakt ist nicht erreichbar',
            'SensorLowBatID'        => 'Batterie des Torkontakts ist schwach',
            'SensorBottomUnreachID' => 'Kontakt unten ist nicht erreichbar',
            'SensorBottomLowBatID'  => 'Batterie des Kontakts unten ist schwach',
        ];
        $faults = [];
        foreach ($texts as $property => $text) {
            if ($this->contactFlag($property)) {
                $faults[] = $text;
            }
        }
        return implode(', ', $faults);
    }

    /** Neue oder behobene Störung melden, dieselbe Störung höchstens einmal pro Stunde. */
    private function checkContacts(): void
    {
        $fault = $this->contactFault();
        $old = $this->ReadAttributeString('ContactFault');
        if ($fault === $old) {
            return;
        }
        $this->WriteAttributeString('ContactFault', $fault);
        $this->addLog('Kontakt', $fault !== '' ? $fault . ': Wochenplan und Feuchte-Automatik starten nicht' : 'Torkontakt ist wieder in Ordnung');
        if ($fault !== '') {
            if ($fault !== $this->GetBuffer('ContactLast') || abs(time() - $this->ReadAttributeInteger('ContactFaultAt')) >= 3600) {
                $this->SetBuffer('ContactLast', $fault);
                $this->WriteAttributeInteger('ContactFaultAt', time());
                $this->WriteAttributeString('ContactTold', $fault);
                $this->notify('Garage: Torkontakt prüfen', $fault . '. Wochenplan und Feuchte-Automatik starten nicht, bis das behoben ist.', 'NotifyFault', 1);
            }
        } elseif ($this->ReadAttributeString('ContactTold') !== '') {
            $this->WriteAttributeString('ContactTold', '');
            $this->notify('Garage: Torkontakt wieder in Ordnung', 'Wochenplan und Feuchte-Automatik dürfen wieder starten.', 'NotifyFault');
        }
        $this->updateTile();
    }

    /** Dauerhafter Hinweis in der Kachel. */
    private function tileHint(): string
    {
        $hints = [];
        if ($this->powerLocked()) {
            $hints[] = 'Lüftung gesperrt: ' . $this->powerText();
        }
        $fault = $this->contactFault();
        if ($fault !== '') {
            $hints[] = $fault . ', Automatik und Plan starten nicht';
        }
        return implode('. ', $hints);
    }

    // ------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------

    private function sensorClosed(): bool
    {
        $sensorID = $this->ReadPropertyInteger('SensorID');
        if ($sensorID <= 0 || !IPS_VariableExists($sensorID)) {
            return false;
        }
        return $this->sensorValueIsClosed(GetValue($sensorID));
    }

    /** Kontakt geschlossen = false/0 (HomeMatic Fensterkontakt STATE), mit Invertierung umkehrbar. */
    private function sensorValueIsClosed($value): bool
    {
        $closed = ((int) $value) === 0;
        return $this->ReadPropertyBoolean('SensorInvert') ? !$closed : $closed;
    }

    /** Tasten der Handsender: Variablen-ID => Aktion, Quelle fürs Protokoll, lang/kurz. */
    private function getRemoteKeys(): array
    {
        $result = [];
        foreach (json_decode($this->ReadPropertyString('Remotes'), true) ?: [] as $index => $row) {
            if (empty($row['Active'])) {
                continue;
            }
            $name = trim((string) ($row['Name'] ?? ''));
            $name = $name !== '' ? $name : (string) ($index + 1);
            for ($i = 1; $i <= 4; $i++) {
                $channel = (int) ($row['Key' . $i] ?? 0);
                if ($channel <= 0 || !IPS_InstanceExists($channel)) {
                    continue; // Taste nicht belegt
                }
                foreach (['PRESS_SHORT' => 'Short', 'PRESS_LONG' => 'Long'] as $ident => $press) {
                    $id = @IPS_GetObjectIDByIdent($ident, $channel);
                    $action = (int) ($row[$press] ?? 0);
                    if ($id === false || !IPS_VariableExists((int) $id) || $action <= 0) {
                        continue;
                    }
                    $result[(int) $id] = [
                        'Action' => $action,
                        'Long'   => $press === 'Long',
                        'Row'    => (int) $index,
                        'Source' => 'Handsender ' . $name . ', Taste ' . $i . ($press === 'Long' ? ' lang' : ' kurz'),
                    ];
                }
            }
        }
        return $result;
    }

    /** Optionaler Kontakt unten: true = ganz zu, false = nicht ganz zu, null = nicht eingerichtet. */
    private function bottomClosed(): ?bool
    {
        $id = $this->ReadPropertyInteger('SensorBottomID');
        if ($id <= 0 || $id === $this->ReadPropertyInteger('SensorID') || !IPS_VariableExists($id)) {
            return null;
        }
        $closed = ((int) GetValue($id)) === 0;
        return $this->ReadPropertyBoolean('SensorBottomInvert') ? !$closed : $closed;
    }

    /** Bestätigt "geschlossen": Kontakt unten, falls vorhanden, sonst der obere Kontakt. */
    private function closedConfirmed(): bool
    {
        return $this->bottomClosed() ?? $this->sensorClosed();
    }

    private function getButtons(): array
    {
        $result = [];
        foreach (json_decode($this->ReadPropertyString('Buttons'), true) ?: [] as $row) {
            $id = (int) ($row['VariableID'] ?? 0);
            if ($id > 0 && IPS_VariableExists($id) && (int) ($row['Action'] ?? 0) > 0) {
                $result[] = ['VariableID' => $id, 'Action' => (int) $row['Action']];
            }
        }
        return $result;
    }

    /** Rufnummer auf nationales Format bringen: +49 171 / 0049171 / 0171 -> 0171... */
    private function normalizeNumber(string $number): string
    {
        $number = preg_replace('/[^0-9+]/', '', $number);
        $cc = preg_replace('/[^0-9]/', '', $this->ReadPropertyString('CountryCode'));
        if ($cc !== '') {
            if (strpos($number, '+' . $cc) === 0) {
                $number = '0' . substr($number, strlen($cc) + 1);
            } elseif (strpos($number, '00' . $cc) === 0) {
                $number = '0' . substr($number, strlen($cc) + 2);
            }
        }
        return str_replace('+', '00', $number);
    }

    /** Vergleich für die angerufene Nummer (FRITZ!Box meldet die MSN oft ohne Vorwahl). */
    private function numberEndsWith(string $a, string $b): bool
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        if (min(strlen($a), strlen($b)) < 4) {
            return false;
        }
        return substr($a, -strlen($b)) === $b || substr($b, -strlen($a)) === $a;
    }

    /** Zeitfenster "HH:MM"–"HH:MM", auch über Mitternacht. Leer = immer ($emptyMeans). */
    private function inTimeWindow(string $from, string $to, bool $emptyMeans = true): bool
    {
        $f = $this->parseTime($from);
        $t = $this->parseTime($to);
        if ($f === null || $t === null || $f === $t) {
            return $emptyMeans;
        }
        $now = (int) date('G') * 60 + (int) date('i');
        return $f < $t ? ($now >= $f && $now < $t) : ($now >= $f || $now < $t);
    }

    private function parseTime(string $value): ?int
    {
        if (!preg_match('/^\s*(\d{1,2}):(\d{2})\s*$/', $value, $m)) {
            return null;
        }
        $minutes = ((int) $m[1]) * 60 + (int) $m[2];
        return (int) $m[2] < 60 && $minutes <= 1440 ? $minutes : null;
    }

    private function countImpulses(array $steps): int
    {
        return count(array_filter($steps, function ($s) {
            return in_array($s['t'], ['imp', 'vent'], true);
        }));
    }

    private function commandName(int $command): string
    {
        $names = [
            self::CMD_OPEN    => 'Öffnen',
            self::CMD_CLOSE   => 'Schließen',
            self::CMD_STOP    => 'Stopp',
            self::CMD_VENT    => 'Lüftung',
            self::CMD_TOGGLE  => 'Umschalten',
            self::CMD_IMPULSE => 'Impuls',
        ];
        return $names[$command] ?? ('Befehl ' . $command);
    }

    private function lock(): bool
    {
        return IPS_SemaphoreEnter('GAR_' . $this->InstanceID, 3000);
    }

    private function unlock(): void
    {
        IPS_SemaphoreLeave('GAR_' . $this->InstanceID);
    }

    private function registerProfiles(): void
    {
        if (!IPS_VariableProfileExists('GAR.Status')) {
            IPS_CreateVariableProfile('GAR.Status', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('GAR.Status', 'Garage');
            $assoc = [
                [self::ST_CLOSED, 'Geschlossen', 0x00AA00],
                [self::ST_OPENING, 'Öffnet', 0xFFAA00],
                [self::ST_OPEN, 'Offen', 0xFF0000],
                [self::ST_CLOSING, 'Schließt', 0xFFAA00],
                [self::ST_STOPPED, 'Gestoppt', 0xFF6600],
                [self::ST_VENT, 'Lüftung', 0x3399FF],
                [self::ST_UNKNOWN, 'Unbekannt', 0x888888],
                [self::ST_FAULT, 'Störung', 0xCC0000],
            ];
            foreach ($assoc as [$value, $name, $color]) {
                IPS_SetVariableProfileAssociation('GAR.Status', $value, $name, '', $color);
            }
        }
        if (!IPS_VariableProfileExists('GAR.Contact')) {
            IPS_CreateVariableProfile('GAR.Contact', VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileIcon('GAR.Contact', 'Garage');
            IPS_SetVariableProfileAssociation('GAR.Contact', false, 'Nicht zu', '', 0xFF6600);
            IPS_SetVariableProfileAssociation('GAR.Contact', true, 'Zu', '', 0x00AA00);
        }
        if (!IPS_VariableProfileExists('GAR.Control')) {
            IPS_CreateVariableProfile('GAR.Control', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('GAR.Control', 'Garage');
            IPS_SetVariableProfileAssociation('GAR.Control', self::CMD_OPEN, 'Öffnen', '', -1);
            IPS_SetVariableProfileAssociation('GAR.Control', self::CMD_CLOSE, 'Schließen', '', -1);
            IPS_SetVariableProfileAssociation('GAR.Control', self::CMD_STOP, 'Stopp', '', -1);
            IPS_SetVariableProfileAssociation('GAR.Control', self::CMD_VENT, 'Lüftung', '', -1);
        }
        if (!IPS_VariableProfileExists('GAR.Percent')) {
            IPS_CreateVariableProfile('GAR.Percent', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileValues('GAR.Percent', 0, 100, 1);
            IPS_SetVariableProfileText('GAR.Percent', '', ' %');
            IPS_SetVariableProfileIcon('GAR.Percent', 'Intensity');
        }
    }
}
