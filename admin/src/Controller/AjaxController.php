<?php
namespace Joomla\Component\RentalotplusDanalock\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\Component\RentalotplusDanalock\Administrator\Helper\DanalockHelper;
use Joomla\Component\RentalotplusDanalock\Administrator\Helper\DanalockConfig;

class AjaxController extends BaseController
{
    private const COMPONENT = 'com_rentalotplus_danalock';

    /** Tasks that change something need a permission beyond core.manage (see access.xml) */
    private const PERMISSIONS = [
        'save_booking_pin' => 'core.create',   // PIN anlegen / ändern und an das Schloss senden
        'delete_pin'       => 'core.delete',   // Slot freigeben
        'clear_log'        => 'core.delete',   // Debug-Log leeren
    ];

    public function execute($task): void
    {
        $app    = Factory::getApplication();
        $config = DanalockConfig::getInstance();
        $helper = new DanalockHelper($config);

        // CSRF-Schutz
        if (!$this->checkToken('request')) {
            $this->sendJson(['success' => false, 'error' => 'Ungültiges Token']);
            return;
        }

        // Task kommt als "ajax.get_bookings" – Prefix "ajax." entfernen
        $action = str_replace('ajax.', '', $task);

        // Zugriff: Komponente verwalten + passende Berechtigung für ändernde Aktionen
        $user = $app->getIdentity();
        if (!$user->authorise('core.manage', self::COMPONENT)) {
            $this->deny($app, 'Keine Berechtigung');
            return;
        }
        if (isset(self::PERMISSIONS[$action])) {
            if (!$user->authorise(self::PERMISSIONS[$action], self::COMPONENT)) {
                $this->deny($app, 'Keine Berechtigung für diese Aktion');
                return;
            }
            // ändernde Aktionen nur per POST
            if (strtoupper($app->input->getMethod()) !== 'POST') {
                $app->setHeader('status', '405', true);
                $this->sendJson(['success' => false, 'error' => 'Nur POST erlaubt']);
                return;
            }
        }

        switch ($action) {
            case 'get_bookings':
                $this->sendJson($helper->getBookings());
                break;
            case 'save_booking_pin':
                $input      = $app->input;
                $this->sendJson($helper->saveBookingPin(
                    $input->getInt('booking_id', 0),
                    $input->getInt('identifier', 0),
                    $input->get('pin', '', 'string'),
                    $input->get('checkin_time', '16:00', 'string'),
                    $input->get('checkout_time', '10:00', 'string')
                ));
                break;
case 'delete_pin':
                // Nur DB-Eintrag löschen, Schloss bleibt unverändert
                // - mit booking_id: Reiter "Buchungen & PINs"
                // - mit identifier (+ device): Reiter "Schloss-Slots"
                if ($app->input->getInt('booking_id', 0) > 0) {
                    $this->sendJson($helper->deletePin($app->input->getInt('booking_id', 0)));
                } else {
                    $this->sendJson($helper->releaseSlot(
                        $app->input->getInt('identifier', 0),
                        $app->input->get('device', '', 'string')
                    ));
                }
                break;
            case 'get_pins':
                $this->sendJson($helper->getPins(
                    $app->input->get('device', '', 'string')
                ));
                break;
            case 'get_cached_slots':
                // nur lesend – zuletzt vom Schloss gelesener Stand aus der Tabelle
                $this->sendJson($helper->getCachedSlots(
                    $app->input->get('device', '', 'string')
                ));
                break;
            case 'get_slot_rules':
                // nur lesend – ein Slot pro Aufruf (die Bridge kann nur einen Befehl gleichzeitig)
                $this->sendJson($helper->getSlotRules(
                    $app->input->getInt('identifier', 0),
                    $app->input->get('device', '', 'string')
                ));
                break;
            case 'lock_status':
                $this->sendJson($helper->getLockStatus(
                    $app->input->get('device', '', 'string')
                ));
                break;
            case 'get_log':
                $limit = $app->input->getInt('limit', 50);
                $this->sendJson($helper->getLogEntries($limit));
                break;
            case 'clear_log':
                $this->sendJson($helper->clearLog());
                break;
            default:
                $this->sendJson(['success' => false, 'error' => 'Unbekannter Task: ' . $action]);
        }
    }

    private function deny($app, string $message): void
    {
        $app->setHeader('status', '403', true);
        $this->sendJson(['success' => false, 'error' => $message]);
    }

    private function sendJson(array $data): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        $app->close();
    }
}
