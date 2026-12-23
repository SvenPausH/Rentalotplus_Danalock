<?php
namespace Joomla\Component\RentalotplusDanalock\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;

class DanalockConfig
{
    private static ?self $instance = null;
    private \Joomla\Registry\Registry $params;
    private array $unitMapping = [];

    private function __construct()
    {
$this->params = ComponentHelper::getParams('com_rentalotplus_danalock');

        // Ein noch im Klartext gespeichertes Passwort (ältere Version) einmalig verschlüsseln
        $stored = (string) $this->params->get('danalock_password', '');
        if ($stored !== '' && !PasswordVault::isEncrypted($stored)) {
            $this->encryptStoredPassword($stored);
        }

        foreach (explode("\n", $this->params->get('unit_mapping', '')) as $line) {
            $line = trim($line);
            if ($line !== '' && strpos($line, ':') !== false) {
                $pos    = strpos($line, ':');
                $unitId = trim(substr($line, 0, $pos));
                $mac    = trim(substr($line, $pos + 1));
                if ($unitId !== '' && $mac !== '') {
                    $this->unitMapping[$unitId] = $mac;
                }
            }
        }
    }

    private function encryptStoredPassword(string $plain): void
    {
        $encrypted = PasswordVault::encrypt($plain);
        if ($encrypted === $plain) {
            return;                                   // keine Verschlüsselung verfügbar
        }

        try {
            $this->params->set('danalock_password', $encrypted);
            $json = $this->params->toString('JSON');
            $db   = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('element') . ' = ' . $db->quote('com_rentalotplus_danalock'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                    ->bind(':params', $json)
            )->execute();
        } catch (\Throwable $e) {
            // das Passwort bleibt dann wie bisher gespeichert; nächster Versuch beim nächsten Aufruf
        }
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    // Generischer Param-Zugriff für den Helper
    public function getParam(string $key, $default = null)
    {
        return $this->params->get($key, $default);
    }

    public function getEmail(): string           { return $this->params->get('danalock_email', ''); }
public function getPassword(): string
    {
        $stored   = (string) $this->params->get('danalock_password', '');
        $password = PasswordVault::decrypt($stored);

        if ($stored !== '' && $password === '') {
            Log::add(
                'Danalock: Das gespeicherte Passwort kann nicht entschlüsselt werden (Joomla-Secret geändert?). '
                . 'Bitte das Passwort in den Optionen neu eingeben.',
                Log::WARNING,
                'com_rentalotplus_danalock'
            );
        }

        return $password;
    }
    public function getDefaultDevice(): string   { return $this->params->get('danalock_device', ''); }
    public function getDefaultCheckin(): string  { return $this->params->get('default_checkin_time', '16:00'); }
    public function getDefaultCheckout(): string { return $this->params->get('default_checkout_time', '10:00'); }
    public function getUnitMapping(): array      { return $this->unitMapping; }
    public function isDebugEnabled(): bool       { return (bool) $this->params->get('debug_enabled', 0); }

    /**
     * Gesperrte Slots (z.B. eigene PIN, Reinigung) aus der Option "locked_slots", z.B. "1,2".
     * Leerzeichen und Semikolons sind erlaubt; ungültige Werte werden ignoriert.
     *
     * @return int[]
     */
    public function getLockedSlots(): array
    {
        $slots = [];
        foreach (preg_split('/[\s,;]+/', (string) $this->params->get('locked_slots', '')) as $part) {
            $n = (int) $part;
            if ($n >= 1 && $n <= 20) {
                $slots[$n] = $n;
            }
        }
        sort($slots);
        return array_values($slots);
    }

    public function isSlotLocked(int $identifier): bool
    {
        return in_array($identifier, $this->getLockedSlots(), true);
    }

    public function getDeviceForUnit(int $unitId): string
    {
        return $this->unitMapping[$unitId] ?? $this->getDefaultDevice();
    }
}
