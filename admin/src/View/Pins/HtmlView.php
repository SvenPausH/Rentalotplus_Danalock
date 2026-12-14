<?php
namespace Joomla\Component\RentalotplusDanalock\Administrator\View\Pins;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\HTML\Helpers\Sidebar;
use Joomla\Component\RentalotplusDanalock\Administrator\Helper\DanalockConfig;

class HtmlView extends BaseHtmlView
{
    public DanalockConfig $config;
public string $rpSidebar = '';
    public bool $canCreate = false;
    public bool $canDelete = false;

    public function display($tpl = null): void
    {
$this->config = DanalockConfig::getInstance();

        // eigene Sprachdatei sicher laden (Titel, Beschriftungen)
        \Joomla\CMS\Factory::getApplication()->getLanguage()
            ->load('com_rentalotplus_danalock', JPATH_ADMINISTRATOR . '/components/com_rentalotplus_danalock');

        $user            = \Joomla\CMS\Factory::getApplication()->getIdentity();
        $this->canCreate = $user->authorise('core.create', 'com_rentalotplus_danalock');
        $this->canDelete = $user->authorise('core.delete', 'com_rentalotplus_danalock');

        // Toolbar
ToolbarHelper::title(Text::_('COM_RENTALOTPLUS_DANALOCK'), 'lock');
        ToolbarHelper::preferences('com_rentalotplus_danalock');

        $this->rpSidebar = $this->buildRentalotSidebar();

        parent::display($tpl);
    }

    /**
     * Zeigt das Rentalot-Plus-Menü auch in der Danalock-Ansicht an,
     * damit die Navigation konsistent bleibt. Ohne Hauptkomponente leer.
     */
    private function buildRentalotSidebar(): string
    {
        $base = JPATH_ADMINISTRATOR . '/components/com_rentalotplus/helpers/';
        if (!ComponentHelper::isEnabled('com_rentalotplus') || !is_file($base . 'admin_helper.php')) {
            return '';
        }

        try {
            require_once $base . 'common_helper.php';
            require_once $base . 'db_helper.php';
            require_once $base . 'admin_helper.php';

// Die Menütexte stehen in den Sprachdateien von Rentalot Plus – hier explizit laden,
            // sonst erscheinen in dieser Ansicht die rohen Schlüssel (COM_RENTALOTPLUS_...)
            \Joomla\CMS\Factory::getApplication()->getLanguage()
                ->load('com_rentalotplus', JPATH_ADMINISTRATOR . '/components/com_rentalotplus');

            \LARP_admin::addSubMenu('danalock');

            return Sidebar::getEntries() ? Sidebar::render() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }
}
