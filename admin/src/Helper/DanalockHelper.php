<?php
namespace Joomla\Component\RentalotplusDanalock\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;

class DanalockHelper
{
    const TOKEN_URL  = 'https://api.danalock.com/oauth2/token';
    const BRIDGE_URL = 'https://bridge.danalockservices.com/bridge/v1/execute';
    const POLL_URL   = 'https://bridge.danalockservices.com/bridge/v1/poll';
    const POLL_WAIT  = 7;
    const DB_LOG_TABLE = '#__rentalot_plus_danalock_log';
    const SLOT_TABLE   = '#__rentalot_plus_danalock_slots';   // zuletzt vom Schloss gelesener Stand

    private DanalockConfig $config;
    private bool $debugEnabled;
    private int  $debugMax;

    public function __construct(DanalockConfig $config)
    {
        $this->config       = $config;
        $this->debugEnabled = (bool) $config->getParam('debug_enabled', 0);
        $this->debugMax     = (int)  $config->getParam('debug_max_entries', 50);
    }

    // -------------------------------------------------------------------------
    // Öffentliche API-Methoden
    // -------------------------------------------------------------------------

    public function getBookings(): array
    {
        // Abgelaufene PIN-Slots automatisch freigeben
        $this->releaseExpiredPins();

        try {
            $db    = Factory::getDbo();
            $today = date('Y-m-d');

            $query = $db->getQuery(true)
                ->select(['b.id', 'b.unit_id', 'b.date_from', 'b.date_to',
                          'b.state', 'b.forenames', 'b.surname'])
                ->from($db->quoteName('#__rentalot_plus_bookings', 'b'))
                ->where('b.state IN (0, 1)')
                ->where('b.date_to >= ' . $db->quote($today))
                ->order('b.date_from ASC');

            $bookings = $db->setQuery($query)->loadAssocList();

            $pinData = $db->setQuery(
                $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__rentalot_plus_danalock_pins'))
            )->loadAssocList('booking_id');

            foreach ($bookings as &$b) {
                $bid = $b['id'];
                if (isset($pinData[$bid])) {
                    $b['pin_identifier'] = (int)$pinData[$bid]['pin_identifier'];
                    $b['pin_code']       = $pinData[$bid]['pin_code'];
                    $b['checkin_time']   = $pinData[$bid]['checkin_time'];
                    $b['checkout_time']  = $pinData[$bid]['checkout_time'];
                } else {
                    $b['pin_identifier'] = null;
                    $b['pin_code']       = '';
                    $b['checkin_time']   = $this->config->getDefaultCheckin();
                    $b['checkout_time']  = $this->config->getDefaultCheckout();
                }
                $b['device'] = $this->config->getDeviceForUnit((int)$b['unit_id']);
            }
            unset($b);   // Referenz aufheben, sonst überschreibt die nächste Schleife mit $b den letzten Eintrag (Duplikat, letzte Buchung fehlt)

                // Belegte Slots sammeln (für Modal-Auswahl)
            $usedSlots = [];
            foreach ($bookings as $b) {
                if ($b['pin_identifier']) {
                    $usedSlots[$b['id']] = $b['pin_identifier'];
                }
            }

            return ['success' => true, 'bookings' => $bookings, 'used_slots' => $usedSlots,
                    'locked_slots' => $this->config->getLockedSlots()];

        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function saveBookingPin(int $bookingId, int $identifier, string $pin,
                                   string $checkin, string $checkout): array
    {
        if ($bookingId <= 0 || $identifier < 1 || $identifier > 20) {
            return ['success' => false, 'error' => 'Ungültige Parameter'];
        }
        if (!preg_match('/^\d{4,10}$/', $pin)) {
            return ['success' => false, 'error' => 'Ungültiger PIN (4–10 Ziffern)'];
        }
        if ($this->config->isSlotLocked($identifier)) {
            return ['success' => false, 'error' => 'Slot ' . $identifier . ' ist gesperrt (Optionen → Gesperrte Slots)'];
        }

        // In Datenbank speichern
        try {
            $db  = Factory::getDbo();
            $obj = (object)[
                'booking_id'     => $bookingId,
                'pin_identifier' => $identifier,
                'pin_code'       => $pin,
                'checkin_time'   => $checkin,
                'checkout_time'  => $checkout,
                'last_updated'   => date('Y-m-d H:i:s'),
            ];

            $existing = $db->setQuery(
                $db->getQuery(true)->select('id')
                    ->from($db->quoteName('#__rentalot_plus_danalock_pins'))
                    ->where('booking_id = ' . $bookingId)
            )->loadResult();

            if ($existing) { $obj->id = $existing; $db->updateObject('#__rentalot_plus_danalock_pins', $obj, 'id'); }
            else            { $db->insertObject('#__rentalot_plus_danalock_pins', $obj); }

        } catch (\Exception $e) {
            return ['success' => false, 'error' => 'DB-Fehler: ' . $e->getMessage()];
        }

        // Gerät ermitteln
        $device = $this->config->getDefaultDevice();
        try {
            $db     = Factory::getDbo();
            $unitId = $db->setQuery(
                $db->getQuery(true)->select('unit_id')
                    ->from($db->quoteName('#__rentalot_plus_bookings'))
                    ->where('id = ' . $bookingId)
            )->loadResult();
            if ($unitId) $device = $this->config->getDeviceForUnit((int)$unitId);
        } catch (\Exception $e) {}

        // PIN ans Schloss senden
        $token = $this->getOAuthToken();
        if (!$token) {
            return ['success' => true, 'saved' => true, 'sent' => false,
                    'error' => 'Gespeichert, aber Token-Fehler'];
        }

        // Schritt 1: Bestehende Zeitregel löschen (falls vorhanden)
        $oldRulesCleared = $this->deleteTimeRestrictionRule($token, $device, $identifier);

        // Schritt 2: PIN setzen
        $result  = $this->executeBridgeCommand(
            $token, $device, 'afi.pin-codes.set-pin-code',
            [(string)$identifier, 'Enabled', $pin],
            'PIN setzen: Booking #' . $bookingId . ', Slot ' . $identifier
        );
        $success = isset($result['result']['afi_status']) && $result['result']['afi_status'] === 0;

        // Schritt 3: Zeitregel erstellen wenn Zeiten angegeben
        $timeResult = null;
        $dateFrom   = null;
        $dateTo     = null;
        if ($checkin && $checkout) {
            // Buchungsdaten (Datum) aus DB laden
            try {
                $db       = Factory::getDbo();
                $booking  = $db->setQuery(
                    $db->getQuery(true)
                        ->select(['date_from', 'date_to'])
                        ->from($db->quoteName('#__rentalot_plus_bookings'))
                        ->where('id = ' . $bookingId)
                )->loadObject();
                $dateFrom = $booking->date_from ?? null;
                $dateTo   = $booking->date_to   ?? null;
            } catch (\Exception $e) {}

            if ($dateFrom && $dateTo) {
                $startArg   = $this->formatTimeArg($dateFrom, $checkin);
                $endArg     = $this->formatTimeArg($dateTo,   $checkout);
                $timeResult = $this->executeBridgeCommand(
                    $token, $device, 'afi.pin-codes.create-time-restriction-rule',
                    [(string)$identifier, $startArg, $endArg],
                    'Zeitregel: Slot ' . $identifier . ' ' . $startArg . ' bis ' . $endArg
                );
            }
        }

        // Zwischenspeicher nachtragen – so muss das Schloss nicht neu ausgelesen werden
        if ($success) {
            $rules = null;                                    // unbekannt → in der Übersicht "?"
            if ($oldRulesCleared) {
                if ($timeResult === null) {
                    $rules = [];                              // keine Zeitregel → dauerhaft
                } elseif (($timeResult['result']['afi_status'] ?? null) === 0 && $dateFrom && $dateTo) {
                    $rules = [[
                        'handle' => $timeResult['result']['handle'] ?? null,
                        'from'   => ['date_time' => self::ruleDateTime($dateFrom, $checkin)],
                        'to'     => ['date_time' => self::ruleDateTime($dateTo, $checkout)],
                    ]];
                }
            }
            $now = date('Y-m-d H:i:s');
            $this->cacheSlot($device, $identifier, [
                'status'        => 2,
                'digits'        => $pin,
                'pins_read_at'  => $now,
                'rules'         => $rules === null ? null : json_encode($rules),
                'rules_read_at' => $rules === null ? null : $now,
            ]);
        }

        return [
            'success'     => true,
            'saved'       => true,
            'sent'        => $success,
            'time_result' => $timeResult,
            'data'        => $result,
        ];
    }

    /**
     * Formatiert ein Datum+Zeit als Danalock-Zeitargument.
     * Format laut API: "YYYY M D HH:MM DISABLED 00:00"
     * Beispiel: "2026 6 13 15:46 DISABLED 00:00"
     *
     * @param string $date  Datum im Format Y-m-d (aus der Buchungstabelle)
     * @param string $time  Uhrzeit im Format HH:MM
     */
    private function formatTimeArg(string $date, string $time): string
    {
        try {
            $d     = new \DateTime($date);
            $year  = $d->format('Y');
            $month = (int)$d->format('n'); // ohne fuehrende Null: 6 nicht 06
            $day   = (int)$d->format('j'); // ohne fuehrende Null: 13 nicht 13
            return $year . ' ' . $month . ' ' . $day . ' ' . $time . ' DISABLED 00:00';
        } catch (\Exception $e) {
            // Fallback: heutiges Datum
            $now = new \DateTime();
            return $now->format('Y') . ' ' . (int)$now->format('n') . ' ' . (int)$now->format('j') . ' ' . $time . ' DISABLED 00:00';
        }
    }

    /**
     * Löscht alle bestehenden Zeitregeln für einen Slot.
     * Fragt zuerst die Regeln ab, extrahiert den 'handle' und löscht ihn.
     * Die Regel-ID heißt beim Danalock 'handle'.
     */
    private function deleteTimeRestrictionRule(string $token, string $device, int $identifier): bool
    {
        try {
            $result = $this->executeBridgeCommand(
                $token, $device,
                'afi.pin-codes.get-time-restriction-rules',
                [(string)$identifier],
                'Zeitregeln abfragen: Slot ' . $identifier
            );

            // Regeln aus der Antwort extrahieren ({"id", "status", "result": {"rules": [...]}})
            $rules = $result['result']['rules']
                  ?? $result['result']['result']['rules']
                  ?? null;
            if (!is_array($rules)) {
                // Abfrage nicht gelungen – alte Regeln bleiben evtl. bestehen (siehe Debug-Log)
                $this->dbLog('EXECUTE_ERROR', 'Zeitregeln für Slot ' . $identifier . ' konnten nicht gelesen werden – alte Regel wird nicht gelöscht', ['result' => $result]);
                return false;
            }
            $allDeleted = true;

            foreach ($rules as $rule) {
                $handle = $rule['handle'] ?? null;
                if ($handle !== null) {
                    $del = $this->executeBridgeCommand(
                        $token, $device,
                        'afi.pin-codes.delete-time-restriction-rule',
                        [(int)$handle],
                        'Zeitregel löschen: Handle ' . $handle
                    );
                    if (($del['result']['afi_status'] ?? null) !== 0) {
                        $allDeleted = false;
                    }
                }
            }
            return $allDeleted;
        } catch (\Exception $e) {
            // Fehler – weiter mit PIN setzen; ob alte Regeln noch da sind, ist dann unbekannt
            return false;
        }
    }

    /**
     * Gibt einen PIN-Slot in der Joomla-DB frei.
     * Das Schloss wird NICHT verändert – der PIN bleibt aktiv
     * und wird beim nächsten Gast einfach überschrieben.
     */
    public function deletePin(int $bookingId): array
    {
        if ($bookingId <= 0) {
            return ['success' => false, 'error' => 'Ungültige Buchungs-ID'];
        }

        try {
            $db = Factory::getDbo();
            $db->setQuery(
                $db->getQuery(true)
                    ->delete($db->quoteName('#__rentalot_plus_danalock_pins'))
                    ->where('booking_id = ' . $bookingId)
            )->execute();

            return ['success' => true, 'message' => 'Slot freigegeben'];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Gibt einen Slot anhand seiner Nummer frei (Reiter "Schloss-Slots").
     * Löscht die Zuordnung Buchung <-> Slot in der Joomla-DB für das angegebene Schloss.
     * Das Schloss selbst wird NICHT verändert – der PIN bleibt aktiv und wird beim nächsten Gast überschrieben.
     */
    public function releaseSlot(int $identifier, string $device = ''): array
    {
        if ($identifier < 1 || $identifier > 20) {
            return ['success' => false, 'error' => 'Ungültiger Slot'];
        }
        if ($device === '') {
            $device = $this->config->getDefaultDevice();
        }

        try {
            $db   = Factory::getDbo();
            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select(['p.id', 'b.unit_id'])
                    ->from($db->quoteName('#__rentalot_plus_danalock_pins', 'p'))
                    ->join('LEFT', $db->quoteName('#__rentalot_plus_bookings', 'b') . ' ON b.id = p.booking_id')
                    ->where('p.pin_identifier = ' . $identifier)
            )->loadAssocList();

            // nur Zuordnungen, die zu diesem Schloss gehören
            $ids = [];
            foreach ($rows as $row) {
                if ($this->config->getDeviceForUnit((int) $row['unit_id']) === $device) {
                    $ids[] = (int) $row['id'];
                }
            }

            if (!$ids) {
                return ['success' => true, 'message' => 'Keine Zuordnung zu einer Buchung vorhanden'];
            }

            $db->setQuery(
                $db->getQuery(true)
                    ->delete($db->quoteName('#__rentalot_plus_danalock_pins'))
                    ->where('id IN (' . implode(',', $ids) . ')')
            )->execute();

            return ['success' => true, 'message' => 'Slot freigegeben'];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Prüft abgelaufene PIN-Zuordnungen und gibt Slots automatisch frei.
     * Wird beim Laden der Buchungen aufgerufen.
     * Ein Slot gilt als abgelaufen wenn date_to + checkout_time in der Vergangenheit liegt.
     */
    public function releaseExpiredPins(): void
    {
        try {
            $db  = Factory::getDbo();
            $now = new \DateTime();

            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select(['p.id', 'p.booking_id', 'p.checkout_time', 'b.date_to'])
                    ->from($db->quoteName('#__rentalot_plus_danalock_pins', 'p'))
                    ->join('INNER', $db->quoteName('#__rentalot_plus_bookings', 'b') . ' ON b.id = p.booking_id')
            )->loadAssocList();

            foreach ($rows as $row) {
                // Abreisezeitpunkt = date_to + checkout_time
                try {
                    $checkoutDt = new \DateTime($row['date_to'] . ' ' . $row['checkout_time']);
                    if ($checkoutDt < $now) {
                        // Abgelaufen – Slot freigeben
                        $db->setQuery(
                            $db->getQuery(true)
                                ->delete($db->quoteName('#__rentalot_plus_danalock_pins'))
                                ->where('id = ' . (int)$row['id'])
                        )->execute();
                    }
                } catch (\Exception $e) {}
            }
        } catch (\Exception $e) {}
    }

    public function getPins(string $device = ''): array
    {
        if (empty($device)) $device = $this->config->getDefaultDevice();

        $token = $this->getOAuthToken();
        if (!$token) return ['success' => false, 'error' => 'Token-Fehler'];

        $result = $this->executeBridgeCommand(
            $token, $device, 'afi.pin-codes.get-pin-codes', ['20'],
            'Alle PINs auslesen'
        );

        $pinCodes = $result['result']['pin_codes'] ?? null;
        if (!is_array($pinCodes)) {
            return ['success' => false, 'error' => 'Schloss hat keine PIN-Liste geliefert (siehe Debug-Log)',
                    'data' => $result];
        }

        // Zwischenspeicher aktualisieren. Hat sich PIN oder Status eines Slots geändert,
        // ist die gespeicherte Gültigkeit nicht mehr verlässlich und wird verworfen.
        $cached = $this->loadSlotCache($device);
        $now    = date('Y-m-d H:i:s');
        foreach ($pinCodes as $p) {
            $id     = (int) ($p['identifier'] ?? 0);
            $status = (int) ($p['status'] ?? 0);
            $digits = (string) ($p['digits'] ?? '');
            if ($id < 1 || $id > 20) continue;

            $fields = ['status' => $status, 'digits' => $digits, 'pins_read_at' => $now];
            $old    = $cached[$id] ?? null;
            if (!$old || (int) $old['status'] !== $status || $old['digits'] !== $digits) {
                $fields['rules']         = $status === 2 ? null : json_encode([]);
                $fields['rules_read_at'] = $status === 2 ? null : $now;
            }
            $this->cacheSlot($device, $id, $fields);
        }

        return ['success' => true, 'data' => $result] + $this->getCachedSlots($device);
    }

    /**
     * Zuletzt vom Schloss gelesener Stand aller Slots (ohne Abfrage am Schloss),
     * dazu die Gäste aus der Joomla-DB und die gesperrten Slots.
     */
    public function getCachedSlots(string $device = ''): array
    {
        if (empty($device)) $device = $this->config->getDefaultDevice();

        $slots = [];
        foreach ($this->loadSlotCache($device) as $id => $row) {
            $slots[] = [
                'identifier'    => $id,
                'status'        => (int) $row['status'],
                'digits'        => $row['digits'],
                'pins_read_at'  => $row['pins_read_at'],
                'rules'         => $row['rules'] === null ? null : json_decode($row['rules'], true),
                'rules_read_at' => $row['rules_read_at'],
            ];
        }

        return [
            'success'      => true,
            'slots'        => $slots,
            'db_pins'      => $this->getDbPins(),
            'locked_slots' => $this->config->getLockedSlots(),
        ];
    }

    /** Gastnamen und Zeiten der vergebenen Slots aus der Joomla-DB */
    private function getDbPins(): array
    {
        $dbPins = [];
        try {
            $db   = Factory::getDbo();
            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select(['p.pin_identifier', 'p.checkin_time', 'p.checkout_time',
                               'b.forenames', 'b.surname'])
                    ->from($db->quoteName('#__rentalot_plus_danalock_pins', 'p'))
                    ->join('LEFT', $db->quoteName('#__rentalot_plus_bookings', 'b')
                           . ' ON b.id = p.booking_id')
            )->loadAssocList();
            foreach ($rows as $row) {
                $dbPins[(int)$row['pin_identifier']] = [
                    'guest_name'    => trim($row['forenames'] . ' ' . $row['surname']),
                    'checkin_time'  => $row['checkin_time'],
                    'checkout_time' => $row['checkout_time'],
                ];
            }
        } catch (\Exception $e) {}

        return $dbPins;
    }

    // -------------------------------------------------------------------------
    // Zwischenspeicher der Slots (Tabelle #__rentalot_plus_danalock_slots)
    // -------------------------------------------------------------------------

    /** @return array<int, array> Zeilen je Slot-Nummer */
    private function loadSlotCache(string $device): array
    {
        try {
            $db   = Factory::getDbo();
            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName(self::SLOT_TABLE))
                    ->where($db->quoteName('device') . ' = ' . $db->quote($device))
                    ->order('identifier ASC')
            )->loadAssocList();
        } catch (\Exception $e) {
            return [];                                        // Tabelle fehlt o.ä. – dann eben ohne Zwischenspeicher
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['identifier']] = $row;
        }
        return $out;
    }

    /** Legt die Zeile eines Slots an oder ändert die angegebenen Felder */
    private function cacheSlot(string $device, int $identifier, array $fields): void
    {
        try {
            $db  = Factory::getDbo();
            $obj = (object) array_merge(['device' => $device, 'identifier' => $identifier], $fields);

            $exists = (int) $db->setQuery(
                $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName(self::SLOT_TABLE))
                    ->where($db->quoteName('device') . ' = ' . $db->quote($device))
                    ->where($db->quoteName('identifier') . ' = ' . $identifier)
            )->loadResult();

            if ($exists) {
                $db->updateObject(self::SLOT_TABLE, $obj, ['device', 'identifier'], true);   // true: NULL-Werte mitschreiben
            } else {
                $db->insertObject(self::SLOT_TABLE, $obj);
            }
        } catch (\Exception $e) {
            $this->dbLog('EXECUTE_ERROR', 'Zwischenspeicher für Slot ' . $identifier . ' nicht geschrieben', ['error' => $e->getMessage()]);
        }
    }

    /** Datum (Y-m-d) + Uhrzeit (HH:MM) im Format der Danalock-Zeitregeln */
    private static function ruleDateTime(string $date, string $time): array
    {
        $d = new \DateTime($date . ' ' . $time);
        return [
            'year'         => (int) $d->format('Y'),
            'month'        => (int) $d->format('n'),
            'day_of_month' => (int) $d->format('j'),
            'hour'         => (int) $d->format('G'),
            'minute'       => (int) $d->format('i'),
        ];
    }

    /**
     * Liest die Zeitregeln (time restriction rules) eines Slots.
     * Keine Regel = PIN gilt dauerhaft, mindestens eine Regel = PIN ist zeitbasiert.
     *
     * Die Bridge führt nur einen Befehl gleichzeitig aus (sonst "BridgeBusy"),
     * deshalb fragt die Oberfläche die Slots nacheinander ab – ein Aufruf pro Slot.
     */
    public function getSlotRules(int $identifier, string $device = ''): array
    {
        if (empty($device)) $device = $this->config->getDefaultDevice();
        if ($identifier < 1 || $identifier > 20) {
            return ['success' => false, 'error' => 'Ungültiger Slot'];
        }

        $token = $this->getOAuthToken();
        if (!$token) return ['success' => false, 'error' => 'Token-Fehler'];

        $raw = $this->executeBridgeCommand(
            $token, $device, 'afi.pin-codes.get-time-restriction-rules',
            [(string) $identifier],
            'Zeitregeln abfragen: Slot ' . $identifier
        );

        $rules = $raw['result']['rules'] ?? $raw['result']['result']['rules'] ?? null;

        $readAt = null;
        if (is_array($rules)) {
            $readAt = date('Y-m-d H:i:s');
            $this->cacheSlot($device, $identifier, ['rules' => json_encode($rules), 'rules_read_at' => $readAt]);
        }

        return [
            'success' => true,
            'slot'    => [
                'identifier' => $identifier,
                'ok'         => is_array($rules),
                'rules'      => is_array($rules) ? $rules : [],
                'permanent'  => is_array($rules) ? count($rules) === 0 : null,
                'read_at'    => $readAt,
                'raw'        => $raw,
            ],
        ];
    }

    public function getLockStatus(string $device = ''): array
    {
        if (empty($device)) $device = $this->config->getDefaultDevice();

        $token = $this->getOAuthToken();
        if (!$token) return ['success' => false, 'error' => 'Token-Fehler'];

        $result = $this->executeBridgeCommand(
            $token, $device, 'afi.lock.get-state', [],
            'Schloss-Status abfragen'
        );
        return ['success' => true, 'data' => $result];
    }

    // -------------------------------------------------------------------------
    // Log-Einträge für die UI
    // -------------------------------------------------------------------------

    public function getLogEntries(int $limit = 50): array
    {
        try {
            $db   = Factory::getDbo();
            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName(self::DB_LOG_TABLE))
                    ->order('id DESC'),
                0, $limit
            )->loadAssocList();
            return ['success' => true, 'entries' => $rows];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function clearLog(): array
    {
        try {
            $db = Factory::getDbo();
            $db->setQuery('TRUNCATE TABLE ' . $db->quoteName(str_replace('#__', $db->getPrefix(), self::DB_LOG_TABLE)))->execute();
            return ['success' => true];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // -------------------------------------------------------------------------
    // Danalock API intern
    // -------------------------------------------------------------------------

    public function getOAuthToken(): ?string
    {
        $session   = Factory::getApplication()->getSession();
        $cached    = $session->get('danalock_token');
        $cachedExp = $session->get('danalock_token_exp', 0);

        if ($cached && time() < $cachedExp - 60) {
            return $cached;
        }

        $password = $this->config->getPassword();

        $postData = http_build_query([
            'grant_type'    => 'password',
            'username'      => $this->config->getEmail(),
            'password'      => $password,
            'client_id'     => 'danalock-web',
            'client_secret' => '',
            'scope'         => '',
        ]);

        $this->dbLog('AUTH', 'Token-Anfrage', [
            'username'        => $this->config->getEmail(),
            'password_length' => strlen($password),      // 0 = kein Passwort gespeichert oder nicht entschlüsselbar
        ]);

        $response = $this->httpPost(self::TOKEN_URL, $postData,
            ['Content-Type: application/x-www-form-urlencoded']);

        if (!$response || !isset($response['access_token'])) {
            $this->dbLog('AUTH_ERROR', 'Token-Anfrage fehlgeschlagen', $response ?? []);
            Log::add('Danalock Token-Fehler: ' . json_encode($response), Log::ERROR, 'com_rentalotplus_danalock');
            return null;
        }

        $token   = $response['access_token'];
        $expires = $response['expires_in'] ?? 3600;
        $session->set('danalock_token', $token);
        $session->set('danalock_token_exp', time() + $expires);

        $this->dbLog('AUTH_OK', 'Token erhalten', ['expires_in' => $expires]);
        return $token;
    }

    /**
     * Sendet einen Befehl an die Bridge und holt das Ergebnis ab.
     *
     * - Die Bridge führt nur einen Befehl gleichzeitig aus. Antwortet sie mit "BridgeBusy",
     *   wird nach kurzer Pause erneut gesendet (bis zu 3 Versuche).
     * - Ist der Befehl beim Abholen noch nicht fertig ("InProgress"), wird nachgefragt,
     *   bis er fertig ist (bis zu ca. 15 Sekunden zusätzlich).
     *
     * Rückgabe: Poll-Antwort {"id", "status", "result": {...}}
     */
    private function executeBridgeCommand(string $token, string $device,
                                          string $operation, array $arguments,
                                          string $description = ''): array
    {
        $body = ['device' => $device, 'operation' => $operation];
        if (!empty($arguments)) $body['arguments'] = $arguments;
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $token];
        $label   = $description ?: $operation;

        $poll = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->dbLog('EXECUTE', $label . ($attempt > 1 ? ' (Versuch ' . $attempt . ')' : ''), [
                'device'    => $device,
                'operation' => $operation,
                'arguments' => $arguments,
            ]);

            $response = $this->httpPost(self::BRIDGE_URL, json_encode($body), $headers);

            if (!$response || !isset($response['id'])) {
                $this->dbLog('EXECUTE_ERROR', 'Keine Job-ID erhalten', ['response' => $response]);
                return ['error' => 'Keine Job-ID erhalten', 'raw' => $response];
            }

            $jobId = $response['id'];
            $this->dbLog('JOB_ID', 'Job-ID erhalten, warte ' . self::POLL_WAIT . 's', ['job_id' => $jobId]);

            sleep(self::POLL_WAIT);
            $poll = $this->httpPost(self::POLL_URL, json_encode(['id' => $jobId]), $headers);

            // noch nicht fertig → nachfragen
            for ($i = 0; $i < 5 && self::jobStatus($poll) === 'inprogress'; $i++) {
                $this->dbLog('POLL_WAIT', $label . ': noch nicht fertig, frage erneut', ['job_id' => $jobId]);
                sleep(3);
                $poll = $this->httpPost(self::POLL_URL, json_encode(['id' => $jobId]), $headers);
            }

            $this->dbLog('POLL_RESULT', $label, ['job_id' => $jobId, 'result' => $poll]);

            if (!self::isBridgeBusy($poll)) {
                break;
            }
            sleep(3);   // Bridge belegt → kurz warten, dann neu senden
        }

        return $poll ?? ['error' => 'Poll-Antwort leer'];
    }

    private static function jobStatus(?array $poll): string
    {
        return strtolower((string) ($poll['status'] ?? $poll['result']['status'] ?? ''));
    }

    private static function isBridgeBusy(?array $poll): bool
    {
        return ($poll['result']['bridge_server_status_text']
                ?? $poll['result']['result']['bridge_server_status_text'] ?? '') === 'BridgeBusy';
    }

    private function httpPost(string $url, $body, array $headers): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $raw      = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) {
            Log::add('Danalock cURL-Fehler: ' . $error, Log::ERROR, 'com_rentalotplus_danalock');
            return null;
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Log::add('Danalock JSON-Fehler (HTTP ' . $httpCode . '): ' . $raw, Log::ERROR, 'com_rentalotplus_danalock');
            return null;
        }

        return $decoded;
    }

    // -------------------------------------------------------------------------
    // Internes Debug-Logging in Datenbank
    // -------------------------------------------------------------------------

    private function dbLog(string $level, string $message, array $context = []): void
    {
        if (!$this->debugEnabled) return;

        try {
            $db  = Factory::getDbo();
            $obj = (object)[
                'created_at' => date('Y-m-d H:i:s'),
                'level'      => $level,
                'message'    => $message,
                'context'    => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            ];
            $db->insertObject(self::DB_LOG_TABLE, $obj);

            // Alte Einträge löschen wenn Maximum erreicht
            $count = $db->setQuery(
                'SELECT COUNT(*) FROM ' . $db->quoteName(self::DB_LOG_TABLE)
            )->loadResult();

            if ($count > $this->debugMax) {
                $db->setQuery(
                    'DELETE FROM ' . $db->quoteName(self::DB_LOG_TABLE) .
                    ' ORDER BY id ASC LIMIT ' . ($count - $this->debugMax)
                )->execute();
            }
        } catch (\Exception $e) {
            // Log-Fehler dürfen die Hauptfunktion nicht unterbrechen
        }
    }
}
