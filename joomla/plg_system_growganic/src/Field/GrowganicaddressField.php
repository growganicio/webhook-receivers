<?php

/**
 * @package     GrowGanic for Joomla
 * @copyright   (C) 2026 CERION SRLS
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace GrowGanic\Plugin\System\Growganic\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\FormField;
use Joomla\CMS\Uri\Uri;

/**
 * Shows the one address GrowGanic sends this site's articles to, ready to copy.
 */
class GrowganicaddressField extends FormField
{
    protected $type = 'Growganicaddress';

    protected function getInput()
    {
        $key     = (string) $this->form->getValue('key', 'params', '');
        $address = rtrim(Uri::root(), '/') . '/?growganic=1&key=' . $key;

        return '<input type="text" class="form-control" readonly onclick="this.select()" value="'
            . htmlspecialchars($address, ENT_QUOTES, 'UTF-8') . '">';
    }
}
