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

    // Geofence-Webhook: Sperre je Absender
    private const HOOK_MAX_FAILS = 5;
    private const HOOK_WINDOW = 900;
    private const HOOK_MAX_SENDERS = 50;

    // PIN für die Visualisierung: Fehlversuche und ansteigende Sperrzeiten in Sekunden
    private const PIN_MAX_FAILS = 5;
    private const PIN_LOCK_STEPS = [300, 900, 3600];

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
        $this->RegisterPropertyInteger('UnreachID', 0);
        $this->RegisterPropertyInteger('DutyCycleID', 0);
        $this->RegisterPropertyInteger('DutyCycleMax', 80);

        // Antrieb
        $this->RegisterPropertyInteger('DriveMode', self::MODE_OPEN_STOP_CLOSE_STOP);
        $this->RegisterPropertyInteger('PauseMs', 1500);
        $this->RegisterPropertyInteger('RuntimeOpen', 15000);
        $this->RegisterPropertyInteger('RuntimeClose', 15000);
        $this->RegisterPropertyInteger('ToleranceMs', 5000);
        $this->RegisterPropertyInteger('ConfirmMs', 8000);
        $this->RegisterPropertyInteger('SensorLeadMs', 1500);

        // Lüftung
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
        $this->RegisterAttributeString('Sequence', '[]');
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

        // Timer (rufen RequestAction mit dem Timernamen auf)
        foreach (['SequenceTimer', 'MotionTimer', 'ConfirmTimer', 'PositionTimer', 'OpenTooLongTimer', 'ImpulseOffTimer', 'ReconnectTimer', 'NearbyTimer', 'PersistTimer', 'AlexaTimer', 'SafetyTimer', 'ScheduleTimer', 'VentCloseTimer', 'HumAutoTimer', 'LogTimer', 'TeachTimer'] as $timer) {
            $this->RegisterTimer($timer, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'' . $timer . '\', 0);');
        }

        $this->RequireParent(self::CLIENT_SOCKET);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);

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

        // Alte Protokolleinträge auch ohne neue Ereignisse löschen
        $this->cleanup();
        $this->SetTimerInterval('LogTimer', 3600000);
        $this->resumeTeach();
        // Einmalig: Rufnummern ohne Bedingung als "unsicher" kennzeichnen
        if (!$this->ReadAttributeBoolean('ConditionMigrated')) {
            $this->SetTimerInterval('PersistTimer', 1000);
        }

        // Nachrichten neu registrieren
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ($message !== IPS_KERNELSTARTED) {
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
        foreach ($this->getButtons() as $button) {
            $this->RegisterReference($button['VariableID']);
            $this->RegisterMessage($button['VariableID'], VM_UPDATE);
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
        $this->updateVentTimers();
        $this->resumeVentClose();
        $this->updateTile();
    }

    public function GetConfigurationForm()
    {
        $form = file_get_contents(__DIR__ . '/form.json');
        $unsafe = $this->unsafeCallers();
        $unsafeText = 'UNSICHER: Diese Einträge öffnen allein über die Rufnummer, und Rufnummern lassen sich fälschen: ' . implode(', ', $unsafe) . '. Bitte eine Bedingung wählen und "Ohne Bedingung öffnen (unsicher)" ausschalten.';
        $form = str_replace('"%UNSAFE_VISIBLE%"', count($unsafe) > 0 ? 'true' : 'false', $form);
        $texts = [
            '%HOOK%'    => $this->hookPath(),
            '%LEARNED%' => $this->learnedInfo(),
            '%UNSAFE%'  => $unsafeText,
            '%PIN%'     => $this->pinInfo(),
            '%TEACH%'   => $this->teachInfo(),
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
        if ($Message === IPS_KERNELSTARTED) {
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
            case 'PinSet':
                $this->setPin($Value);
                break;
            case 'PinClear':
                if ($this->formAllowed($Value, true)) {
                    $this->WriteAttributeString('PinHash', '');
                    $this->WriteAttributeString('PinState', '{}');
                    $this->addLog('Formular', 'PIN für die Visualisierung gelöscht');
                    $this->UpdateFormField('PinInfo', 'caption', $this->pinInfo());
                    $this->updateTile();
                    $this->formMessage('PIN gelöscht. Das Tor lässt sich in der Visualisierung wieder ohne PIN öffnen.');
                }
                break;
            case 'TeachStart':
                if ($this->formAllowed($Value, true)) {
                    $this->startTeach();
                }
                break;
            case 'TeachStop':
            case 'TeachTimer':
                $this->endTeach();
                break;
            case 'LogTimer':
                $this->cleanup();
                break;
            case 'CallControl':
                $this->SetValue('CallControl', (bool) $Value);
                $this->addLog('Visualisierung', 'Anrufsteuerung ' . ($Value ? 'aktiviert' : 'gesperrt'));
                $this->updateTile();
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
            case 'HumAutoActive':
                $this->SetValue('HumAutoActive', (bool) $Value);
                $this->addLog('Visualisierung', 'Feuchte-Automatik ' . ($Value ? 'eingeschaltet' : 'ausgeschaltet'));
                $this->updateVentTimers();
                $this->updateTile();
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
            case 'ReconnectTimer':
                $this->reconnect();
                break;
            case 'NearbyTimer':
                $this->SetTimerInterval('NearbyTimer', 0);
                $this->SetValue('Nearby', false);
                $this->addLog('Geofence', 'In der Nähe nach Zeitablauf zurückgesetzt');
                $this->updateTile();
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
            case 'SafetyTimer':
                $this->onSafetyTimer();
                break;
            case 'AlexaTimer':
                $this->onAlexaTimer();
                break;
            case 'AlexaSay':
                $this->alexaDeliver((string) $Value);
                break;
            case 'AlexaTest':
                $this->alexaAnnounce($this->alexaText('AlexaTextOpen'), true);
                $this->formMessage('Testansage gesendet.');
                break;
            case 'PersistTimer':
                $this->persistLearnedRuntimes();
                break;
            case 'LearnReset':
                $this->WriteAttributeInteger('LearnedOpen', 0);
                $this->WriteAttributeInteger('LearnedClose', 0);
                $this->UpdateFormField('LearnedInfo', 'caption', $this->learnedInfo());
                $this->addLog('Einlernen', 'Gelernte Laufzeiten gelöscht, es gelten die Werte aus dem Formular');
                $this->formMessage('Gelernte Laufzeiten gelöscht.');
                break;
            case 'LearnClose':
                if ($this->formAllowed($Value)) {
                    $this->learnCloseStart();
                }
                break;
            case 'LearnOpenStart':
                if ($this->formAllowed($Value)) {
                    $this->learnOpenStart();
                }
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
                if ($this->formAllowed($Value)) {
                    $this->runCommand(self::CMD_IMPULSE, 'Test');
                }
                break;
            case 'TestCall':
                if ($this->formAllowed($Value)) {
                    $this->HandleCall((string) $this->formValue($Value), '');
                    // Kann im Anlernmodus eine volle Rufnummer enthalten, daher nicht in den Debug
                    $this->formMessage('Testanruf ausgewertet: ' . $this->GetValue('LastCaller'), false);
                }
                break;
            case 'ClearLog':
                $this->WriteAttributeString('Log', '[]');
                $this->renderLog();
                break;
            case 'SetState':
                // Manuelle Korrektur aus dem Formular
                if (!$this->formAllowed($Value)) {
                    break;
                }
                $Value = $this->formValue($Value);
                $this->cancelSequence();
                $this->applyState((int) $Value, in_array((int) $Value, [self::ST_OPEN, self::ST_STOPPED, self::ST_VENT, self::ST_OPENING], true) ? 1 : -1);
                $this->addLog('Formular', 'Status manuell gesetzt: ' . self::STATE_NAMES[(int) $Value]);
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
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
        $targets = array_filter(array_map('trim', explode(',', $this->ReadPropertyString('TargetNumbers'))));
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
        if ($state === self::ST_OPEN || $state === self::ST_OPENING) {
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

    private function runCommand(int $command, string $source): void
    {
        if (!$this->lock()) {
            $this->addLog($source, 'Befehl verworfen, Modul beschäftigt');
            return;
        }
        try {
            $this->WriteAttributeString('LearnMode', '');
            $steps = $this->plan($command, $source);
            if (!in_array($source, ['Wochenplan', 'Feuchte-Automatik'], true) && $this->ReadAttributeFloat('VentCloseAt') > 0) {
                // Jemand anderes bedient das Tor: geplantes Schließen verwerfen
                $this->WriteAttributeFloat('VentCloseAt', 0.0);
                $this->SetTimerInterval('VentCloseTimer', 0);
            }
            if ($steps === null) {
                return; // nichts zu tun, bereits protokolliert
            }
            $this->cancelSequence();
            $this->addLog($source, $this->commandName($command) . ' (aus ' . self::STATE_NAMES[$this->state()] . ', ' . $this->countImpulses($steps) . ' Impuls(e))');
            $this->WriteAttributeString('Sequence', json_encode($steps));
        } finally {
            $this->unlock();
        }
        $this->processSequence();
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
                    return [$imp];
                }
                $this->addLog($source, 'Stopp: Tor fährt nicht');
                return null;

            case self::CMD_VENT:
                if ($mode === self::MODE_OPEN_CLOSE) {
                    $this->addLog($source, 'Lüftung braucht die Impulsfolge Auf-Stopp-Zu-Stopp');
                    return null;
                }
                if ($state === self::ST_VENT) {
                    $this->addLog($source, 'Lüftung: Tor steht bereits in Lüftungsposition');
                    return null;
                }
                $vent = [
                    $imp,
                    ['t' => 'wait', 'ms' => max(100, $this->ReadPropertyInteger('VentMs') + $this->ReadPropertyInteger('LatencyMs'))],
                    ['t' => 'vent'],
                ];
                if ($state === self::ST_CLOSED) {
                    return $vent;
                }
                // Erst schließen (Referenz), dann Lüftung
                $close = $this->plan(self::CMD_CLOSE, $source) ?? [];
                $timeout = $this->runtimeClose() + $this->ReadPropertyInteger('ToleranceMs') + $this->ReadPropertyInteger('PauseMs') * 2;
                return array_merge($close, [['t' => 'closed', 'ms' => $timeout, 'soft' => false], $pause], $vent);
        }
        return null;
    }

    /**
     * Referenzfahrt bei unbekanntem Zustand: Impuls, auf "zu" warten, ggf. wiederholen.
     * Bei Auf-Stopp-Zu-Stopp ist das Tor nach spätestens 4 Impulsen geschlossen.
     */
    private function referenceSteps(): array
    {
        if ($this->sensorClosed()) {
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
            $this->SetTimerInterval('SequenceTimer', 0);
            $steps = json_decode($this->ReadAttributeString('Sequence'), true) ?: [];
            while (count($steps) > 0) {
                $step = $steps[0];
                switch ($step['t']) {
                    case 'imp':
                    case 'vent':
                        array_shift($steps);
                        if (!$this->sendImpulse()) {
                            $this->abortSequence($this->GetBuffer('ImpulseError'), true);
                            return;
                        }
                        if ($step['t'] === 'vent') {
                            $this->applyState(self::ST_VENT, 1);
                            $this->addLog('Modul', 'Lüftungsposition erreicht');
                        }
                        break;

                    case 'wait':
                        array_shift($steps);
                        $this->WriteAttributeString('Sequence', json_encode($steps));
                        $this->SetTimerInterval('SequenceTimer', max(1, (int) $step['ms']));
                        return;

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
                            return;
                        }
                        $this->WriteAttributeFloat('SeqDeadline', 0.0);
                        if (!empty($step['soft'])) {
                            array_shift($steps);
                            break;
                        }
                        $this->abortSequence('Tor wurde nicht geschlossen');
                        $this->applyState(self::ST_FAULT, $this->ReadAttributeInteger('Direction'));
                        $this->notify('Garage: Störung', 'Das Tor hat die Endlage "zu" nicht erreicht. Bitte vor Ort prüfen.', 'NotifyFault', 1);
                        return;

                    default:
                        array_shift($steps);
                }
            }
            $this->WriteAttributeString('Sequence', '[]');
        } finally {
            $this->unlock();
        }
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
    }

    private function abortSequence(string $reason, bool $actorProblem = false): void
    {
        $this->cancelSequence();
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

    private function applyState(int $newState, int $newDir, ?float $forcePosition = null): void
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
        if ($newState === self::ST_OPENING) {
            $ms = $learning ? 120000 : (int) max(1000, (100 - $position) / 100 * $this->runtimeOpen());
            $this->SetTimerInterval('MotionTimer', $ms);
            $this->SetTimerInterval('PositionTimer', 1000);
            if ($oldState === self::ST_CLOSED && $this->sensorClosed()) {
                $this->SetTimerInterval('ConfirmTimer', $this->ReadPropertyInteger('ConfirmMs'));
            }
        } elseif ($newState === self::ST_CLOSING) {
            $ms = $learning ? 120000 : (int) max(500, $position / 100 * $this->runtimeClose());
            $this->SetTimerInterval('MotionTimer', $ms);
            $this->SetTimerInterval('PositionTimer', 1000);
        }

        // Offen-Überwachung
        if ($newState !== self::ST_CLOSED) {
            $this->SetTimerInterval('SafetyTimer', 0);
        }
        if ($oldState === self::ST_VENT && $newState !== self::ST_VENT && $this->ReadAttributeFloat('VentCloseAt') > 0) {
            // Tor hat die Lüftung verlassen: geplantes Schließen verwerfen
            $this->WriteAttributeFloat('VentCloseAt', 0.0);
            $this->SetTimerInterval('VentCloseTimer', 0);
        }
        if ($newState === self::ST_CLOSED) {
            $this->SetTimerInterval('OpenTooLongTimer', 0);
            $this->SetTimerInterval('ConfirmTimer', 0);
        } elseif ($oldState === self::ST_CLOSED) {
            $this->WriteAttributeInteger('OpenNotifyCount', 0);
            $this->WriteAttributeFloat('OpenNotifyLast', 0.0);
            if ($this->ReadPropertyInteger('OpenTooLongMin') > 0) {
                $this->SetTimerInterval('OpenTooLongTimer', $this->ReadPropertyInteger('OpenTooLongMin') * 60000);
            }
        }

        if ($oldState !== $newState) {
            $this->SendDebug('Status', self::STATE_NAMES[$oldState] . ' -> ' . self::STATE_NAMES[$newState], 0);
            if (in_array($newState, [self::ST_CLOSED, self::ST_OPEN, self::ST_VENT], true)) {
                $this->notify('Garage', 'Tor ist jetzt ' . self::STATE_NAMES[$newState] . '.', 'NotifyMovement');
            }
            if ($oldState === self::ST_CLOSED) {
                $this->WriteAttributeFloat('OpenSince', $now);
            }
            $this->alexaOnState($newState);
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
        $state = $this->state();

        if ($this->sensorClosed()) {
            if (in_array($state, [self::ST_VENT, self::ST_STOPPED, self::ST_OPEN], true) && $this->ReadAttributeBoolean('StandContact')) {
                // Kontakt meldete schon beim Anhalten "zu" (z. B. niedrige Lüftung): Position bleibt
                $this->SetTimerInterval('MotionTimer', 0);
                $this->SetTimerInterval('PositionTimer', 0);
                $this->SetValue('Position', (int) round($this->currentPosition()));
                return;
            }
            if ($state !== self::ST_CLOSED) {
                $this->addLog('Modul', 'Status ' . (self::STATE_NAMES[$state] ?? '?') . ' -> Geschlossen (Kontakt meldet zu)');
            }
            $this->applyState(self::ST_CLOSED, -1);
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
     * Die Position ergibt sich aus der Laufzeit. Der Kontakt ist eine zusätzliche
     * Sicherheit: Er meldet "zu" kurz vor der echten Endlage, erkennt Bedienung von
     * außen (Handsender, Wandtaster) und ein Wiederauffahren beim Schließen.
     */
    private function onSensor(bool $closed): void
    {
        $state = $this->state();
        $this->SetValue('Contact', $closed);
        $this->SetTimerInterval('ConfirmTimer', 0);
        $this->updateTile();

        if ($closed) {
            $this->SetTimerInterval('SafetyTimer', 0);
            if ($this->ReadAttributeString('LearnMode') === 'close') {
                // Für das Einlernen merken, wie lange das Tor nach "Kontakt zu" noch fährt
                $this->WriteAttributeFloat('LearnSensorAt', microtime(true));
                $this->addLog('Einlernen', 'Kontakt meldet zu, Tor fährt bis zur Endlage weiter');
                return;
            }
            if ($state === self::ST_CLOSING) {
                $this->addLog('Sensor', 'Kontakt meldet zu, Endlage folgt über die Laufzeit');
                return;
            }
            if ($state === self::ST_CLOSED) {
                return;
            }
            // Tor schließt ohne passenden Status (Handsender, Wandtaster oder Referenzfahrt):
            // restliche Fahrt bis zur Endlage über die gelernte Nachlaufzeit
            $lead = max(0, $this->ReadPropertyInteger('SensorLeadMs'));
            $position = min(100.0, $lead / max(1, $this->runtimeClose()) * 100);
            $wasUnsafe = in_array($state, [self::ST_FAULT, self::ST_UNKNOWN], true);
            $this->applyState(self::ST_CLOSING, -1, $position);
            $this->addLog('Sensor', 'Kontakt meldet zu' . ($wasUnsafe ? ', Status wird wieder verlässlich' : ', Tor wurde von außen geschlossen'));
            return;
        }

        // Kontakt meldet "nicht zu"
        $this->WriteAttributeBoolean('StandContact', false);
        $external = (microtime(true) - $this->ReadAttributeFloat('LastImpulse')) * 1000 > $this->ReadPropertyInteger('ConfirmMs');
        if ($state === self::ST_CLOSING && $this->ReadAttributeString('LearnMode') === '') {
            // Tor ist beim Schließen wieder aufgefahren (Lichtschranke, Hindernis)
            $this->cancelSequence();
            $this->applyState(self::ST_OPENING, 1);
            $this->addLog('Sensor', 'Tor fährt beim Schließen wieder auf (Lichtschranke/Hindernis?)');
            $this->notify('Garage: Tor wieder aufgefahren', 'Das Tor ist beim Schließen wieder aufgefahren (Lichtschranke oder Hindernis?).', 'NotifyFault', 1);
            return;
        }
        if ($state !== self::ST_CLOSED) {
            return; // Fahrt läuft über die Laufzeit
        }
        $this->applyState(self::ST_OPENING, 1);
        if ($external) {
            $this->addLog('Sensor', 'Tor öffnet ohne Modulbefehl (Handsender/Wandtaster)');
            $this->notify('Garage', 'Tor wurde ohne Modulbefehl geöffnet (Handsender oder Wandtaster).', 'NotifyExternal');
        } else {
            $this->addLog('Sensor', 'Tor hat sich geöffnet');
        }
        if ($this->inTimeWindow($this->ReadPropertyString('NightFrom'), $this->ReadPropertyString('NightTo'), false)) {
            $this->notify('Garage nachts geöffnet', 'Das Garagentor wurde um ' . date('H:i') . ' Uhr geöffnet.', 'NotifyNight', 1);
        }
    }

    private function onSafetyTimer(): void
    {
        $this->SetTimerInterval('SafetyTimer', 0);
        if ($this->state() === self::ST_CLOSED && !$this->sensorClosed()) {
            $this->cancelSequence();
            $this->applyState(self::ST_FAULT, -1);
            $this->addLog('Modul', 'Störung: Laufzeit Zu abgelaufen, Kontakt meldet nicht zu');
            $this->notify('Garage: Störung', 'Das Tor sollte laut Laufzeit zu sein, der Kontakt meldet aber nicht zu. Bitte vor Ort prüfen.', 'NotifyFault', 1);
        }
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

        // Tastendruck während einer laufenden Sequenz bricht ab und stoppt
        if ($this->sequenceActive()) {
            $this->cancelSequence();
            $this->addLog($source, 'Sequenz durch Tastendruck abgebrochen');
            if (in_array($this->state(), [self::ST_OPENING, self::ST_CLOSING], true)) {
                $this->runCommand(self::CMD_STOP, $source);
            }
            return;
        }
        foreach ($actions as $action) {
            $this->runCommand((int) $action, $source);
        }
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
            $this->applyState(self::ST_OPEN, 1);
            $this->addLog('Modul', 'Tor offen (Laufzeit abgelaufen)');
        } elseif ($state === self::ST_CLOSING) {
            if ($this->ReadAttributeString('LearnMode') === 'close') {
                $this->WriteAttributeString('LearnMode', '');
                $this->addLog('Einlernen', 'Messung Laufzeit Zu nach 120 s abgebrochen');
            }
            $this->applyState(self::ST_CLOSED, -1);
            $this->addLog('Modul', 'Tor geschlossen (Laufzeit abgelaufen)');
            if (!$this->sensorClosed()) {
                // Sicherheit: Kontakt muss spätestens nach der Toleranz "zu" melden
                $this->SetTimerInterval('SafetyTimer', max(500, $this->ReadPropertyInteger('ToleranceMs')));
            }
            if ($this->sequenceActive()) {
                $this->processSequence();
            }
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
            $this->cancelSequence();
            $this->WriteAttributeString('LearnMode', '');
            $this->applyState(self::ST_CLOSED, -1);
            $this->addLog('Modul', 'Störung: Tor hat auf den Impuls nicht reagiert');
            $this->notify('Garage: Störung', 'Das Tor hat auf den Impuls nicht reagiert und ist weiterhin zu.', 'NotifyFault', 1);
        }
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
        if (!$this->ReadAttributeBoolean('ConditionMigrated')) {
            $changed = $this->migrateConditions() || $changed;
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
        return 'Aktive Laufzeiten: Auf ' . number_format($this->runtimeOpen() / 1000, 1, ',', '') . ' s, Zu ' . number_format($this->runtimeClose() / 1000, 1, ',', '') . ' s';
    }

    private function learnCloseStart(): void
    {
        // Der Sensor entscheidet, nicht der berechnete Status: Tor muss ganz offen stehen.
        if ($this->sensorClosed()) {
            $this->formMessage('Der Sensor meldet "zu". Bitte das Tor zuerst ganz öffnen, dann erneut starten.');
            return;
        }
        $this->cancelSequence();
        $this->applyState(self::ST_OPEN, 1);
        $this->WriteAttributeFloat('LearnStart', microtime(true));
        $this->WriteAttributeString('LearnMode', 'close');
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
            $this->addLog('Einlernen', 'Nachlauf nach Kontakt zu: ' . number_format($lead / 1000, 1, ',', '') . ' s');
        }
        $this->addLog('Einlernen', 'Laufzeit Zu gemessen: ' . number_format($ms / 1000, 1, ',', '') . ' s');
        $this->formMessage('Laufzeit Zu gespeichert: ' . number_format($ms / 1000, 1, ',', '') . ' s');
        $this->saveLearnedRuntime('close', $ms);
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
        $this->applyState(self::ST_OPEN, 1);
        $this->addLog('Einlernen', 'Laufzeit Auf gemessen: ' . number_format($ms / 1000, 1, ',', '') . ' s');
        $this->saveLearnedRuntime('open', $ms);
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
        IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', \'SendNotification\', ' . var_export($payload, true) . ');');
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

    private function setPin($value): void
    {
        if (!$this->formAllowed($value, true)) {
            return;
        }
        $pin = (string) $this->formValue($value);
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

    /** Wert einer Formular-Aktion: {"k": Schlüssel, "v": Wert} oder direkt der Wert. */
    private function formValue($value)
    {
        $data = is_string($value) ? json_decode($value, true) : null;
        return is_array($data) ? ($data['v'] ?? '') : $value;
    }

    /**
     * Aktionen, die das Tor bewegen oder Schutzfunktionen ändern, sind bei gesetzter PIN
     * ($always: immer) nur aus dem Konfigurationsformular erlaubt.
     */
    private function formAllowed($value, bool $always = false): bool
    {
        if (!$always && !$this->pinActive()) {
            return true;
        }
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
        IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', \'AlexaSay\', ' . var_export($text, true) . ');');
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
        if (!$this->GetValue('VentPlanActive')) {
            return;
        }
        $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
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
            $done[$row['_key']] = $today;
            $this->WriteAttributeString('ScheduleDone', json_encode($done));
            $minutes = (int) $row['Duration'];

            if ($this->state() !== self::ST_CLOSED) {
                $this->addLog('Wochenplan', 'Lüftung ' . $row['Start'] . ' übersprungen: Tor ist ' . self::STATE_NAMES[$this->state()]);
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
            $this->WriteAttributeFloat('PlanVentStart', microtime(true));
            $this->WriteAttributeBoolean('VentByAuto', false);
            $this->WriteAttributeBoolean('VentCloseWarned', false);
                $this->WriteAttributeFloat('VentCloseAt', microtime(true) + $minutes * 60);
            $this->runCommand(self::CMD_VENT, 'Wochenplan');
            $this->SetTimerInterval('VentCloseTimer', $minutes * 60000);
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
            $this->WriteAttributeBoolean('VentCloseWarned', true);
            $this->WriteAttributeFloat('VentCloseAt', microtime(true) + $warn);
            $this->SetTimerInterval('VentCloseTimer', $warn * 1000);
            $this->addLog($source, 'Vorwarnung: Tor schließt in ' . $warn . ' Sekunden' . ($reason !== '' ? ' (' . $reason . ')' : ''));
            $this->notify('Garage schließt gleich', $source . ': Tor schließt in ' . $warn . ' Sekunden. Abbrechen: in der Kachel Stopp drücken.', 'NotifyVentPlan', 1);
            if ($this->GetValue('AlexaActive')) {
                $this->alexaAnnounce($this->ReadPropertyString('VentWarnText'), true);
            }
            return;
        }
        $this->endVentClose();
        $this->WriteAttributeFloat('LastAutoVentEnd', microtime(true));
        $this->runCommand(self::CMD_CLOSE, $source);
        $this->notify('Garage schließt', $source . ': Tor wird geschlossen.', 'NotifyVentPlan');
    }

    /** Grund, warum nicht automatisch geschlossen werden darf, oder null. */
    private function ventCloseBlocked(): ?string
    {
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

    /** Feuchte-Automatik: lüftet ohne feste Termine, wenn die Werte passen. Nur aus "zu". */
    private function onHumAutoTimer(): void
    {
        if (!$this->GetValue('HumAutoActive') || !$this->humSensorsSet()) {
            return;
        }
        if ($this->state() !== self::ST_CLOSED || $this->ReadAttributeFloat('VentCloseAt') > 0) {
            return; // nur aus geschlossenem Tor, kein Eintrag nötig
        }
        if (!$this->inTimeWindow($this->ReadPropertyString('HumAutoFrom'), $this->ReadPropertyString('HumAutoTo'))) {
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
        $this->WriteAttributeFloat('PlanVentStart', microtime(true));
        $this->WriteAttributeBoolean('VentByAuto', true);
        $this->WriteAttributeBoolean('VentCloseWarned', false);
        $this->WriteAttributeFloat('VentCloseAt', microtime(true) + $minutes * 60);
        $this->runCommand(self::CMD_VENT, 'Feuchte-Automatik');
        $this->SetTimerInterval('VentCloseTimer', $minutes * 60000);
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
        $this->SetTimerInterval('VentCloseTimer', (int) max(5000, ($at - microtime(true)) * 1000));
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
        return ((int) $m[1]) * 60 + (int) $m[2];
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
