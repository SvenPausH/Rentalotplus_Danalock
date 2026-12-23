<?php
namespace Joomla\Component\RentalotplusDanalock\Administrator\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\PasswordField;
use Joomla\CMS\Language\Text;
use Joomla\Component\RentalotplusDanalock\Administrator\Helper\PasswordVault;
use Joomla\Registry\Registry;

/**
 * Passwortfeld für die Danalock-Optionen.
 *
 * - Das gespeicherte Passwort (auch in verschlüsselter Form) wird nie an den Browser ausgegeben:
 *   das Feld ist beim Öffnen leer und zeigt nur einen Hinweis, dass ein Passwort gespeichert ist.
 * - Beim Speichern wird ein neu eingegebenes Passwort verschlüsselt (PasswordVault).
 *   Bleibt das Feld leer, bleibt das gespeicherte Passwort unverändert.
 * - Das passiert in filter() dieses Feldes und hängt damit nicht von einem filter-Attribut in config.xml ab.
 */
class DanalockPasswordField extends PasswordField
{
    protected $type = 'DanalockPassword';

    private function storedValue(): string
    {
        return (string) ComponentHelper::getParams('com_rentalotplus_danalock')->get('danalock_password', '');
    }

    protected function getLayoutData()
    {
        $data          = parent::getLayoutData();
        $data['value'] = '';

        if ($this->storedValue() !== '') {
            $data['hint'] = $this->keepHint();
        }

        return $data;
    }

    public function filter($value, $group = null, ?Registry $input = null)
    {
        $value = (string) $value;

        if ($value === '') {
            // Feld leer gelassen: gespeichertes Passwort behalten (ein noch unverschlüsselter Altwert wird dabei verschlüsselt)
            return PasswordVault::encrypt($this->storedValue());
        }

        return PasswordVault::encrypt($value);
    }

    private function keepHint(): string
    {
        $lang = Factory::getApplication()->getLanguage();
        $key  = 'COM_RENTALOTPLUS_DANALOCK_PASSWORD_KEEP';

        if ($lang->hasKey($key)) {
            return Text::_($key);
        }

        return strncmp($lang->getTag(), 'de', 2) === 0
            ? 'Gespeichert – leer lassen, um es beizubehalten'
            : 'Stored – leave empty to keep it';
    }
}
