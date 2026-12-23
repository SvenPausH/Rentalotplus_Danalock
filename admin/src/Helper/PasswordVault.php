<?php
namespace Joomla\Component\RentalotplusDanalock\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

/**
 * Speichert das Danalock-Passwort verschlüsselt statt im Klartext in den Komponentenparametern.
 *
 * - Verfahren: libsodium secretbox (XSalsa20-Poly1305), zufälliger Nonce pro Wert
 * - Schlüssel: abgeleitet aus dem "secret" der Joomla configuration.php
 *   (Ändert sich dieses Secret, muss das Passwort in den Optionen neu eingegeben werden.)
 * - Schützt vor Auslesen aus Datenbank-Dumps, Backups und Parameter-Exports,
 *   nicht vor jemandem, der Zugriff auf die Dateien des Servers hat.
 * - Werte ohne Präfix gelten als älterer Klartext und werden weiter gelesen.
 */
final class PasswordVault
{
    private const PREFIX = 'rpdl1:';

    private static function key(): string
    {
        $secret = (string) Factory::getApplication()->get('secret');

        return sodium_crypto_generichash(
            'com_rentalotplus_danalock|' . $secret,
            '',
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES
        );
    }

    public static function isEncrypted(string $value): bool
    {
        return strncmp($value, self::PREFIX, strlen(self::PREFIX)) === 0;
    }

    public static function isAvailable(): bool
    {
        return function_exists('sodium_crypto_secretbox') && function_exists('random_bytes');
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '' || self::isEncrypted($plain) || !self::isAvailable()) {
            return $plain;
        }

        $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, self::key());

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    /** Gibt das Klartext-Passwort zurück, oder '' wenn es nicht entschlüsselt werden kann */
    public static function decrypt(string $stored): string
    {
        if (!self::isEncrypted($stored)) {
            return $stored;                       // älterer Klartext-Wert
        }
        if (!self::isAvailable()) {
            return '';
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }

        $nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain  = sodium_crypto_secretbox_open($cipher, $nonce, self::key());

        return $plain === false ? '' : $plain;
    }

    /**
     * Formularfilter: Joomla ruft dies beim Speichern der Komponenten-Optionen auf
     * (config.xml: filter="...PasswordVault::filter"). Bereits verschlüsselte Werte bleiben unverändert.
     */
    public static function filter($value)
    {
        return self::encrypt((string) $value);
    }
}
