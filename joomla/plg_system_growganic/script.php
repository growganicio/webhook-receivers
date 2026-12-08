<?php

/**
 * @package     GrowGanic for Joomla
 * @copyright   (C) 2026 CERION SRLS
 * @license     GNU General Public License version 2 or later; see LICENSE
 *
 * After the installation: the plugin is switched on, given its own key and signing secret, the category the
 * site's articles live in and an author, and the address and secret to paste into GrowGanic are shown.
 * Nothing else is left to set up.
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

class PlgSystemGrowganicInstallerScript
{
    public function postflight($type, $parent)
    {
        // Whatever happens here, the installation itself has succeeded: it is never failed for a message.
        try {
            return $this->finish((string) $type);
        } catch (\Throwable $e) {
            return true;
        }
    }

    private function finish(string $type): bool
    {
        if (!\in_array($type, ['install', 'update', 'discover_install'], true)) {
            return true;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['extension_id', 'params']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('growganic'));
        $db->setQuery($query, 0, 1);
        $row = $db->loadObject();

        if (!$row) {
            return true;
        }

        $params = new Registry((string) $row->params);

        // No key yet: this is the plugin's first installation on this site.
        $fresh = (string) $params->get('key', '') === '';

        // A package made for one site carries that site's key and choices (preset.php, beside this
        // file in the package only: it is read once here and never copied onto the site).
        // It applies only to a first installation: a site already connected keeps its own key and
        // secret, so an update never changes what GrowGanic must send.
        $preset = is_file(__DIR__ . '/preset.php') ? (array) include __DIR__ . '/preset.php' : [];
        $ours   = false;

        if ($fresh) {
            foreach (['key', 'secret'] as $name) {
                $value = preg_replace('/[^A-Za-z0-9]/', '', (string) ($preset[$name] ?? ''));

                if ($value !== '' && (string) $params->get($name, '') === '') {
                    $params->set($name, $value);
                    $ours = $ours || $name === 'key';
                }
            }
        }

        // Joomla has already written the form's own default by now, so the choice made for this site
        // is applied whenever this installation is the one that gave the site its key.
        if (isset($preset['state']) && $ours) {
            $params->set('state', (int) $preset['state'] === 0 ? 0 : 1);
        }

        if ((string) $params->get('key', '') === '') {
            $params->set('key', bin2hex(random_bytes(20)));
        }

        // A first installation is signed from the start: it makes its own signing secret too. An
        // update never adds one, so a site already connected without a secret keeps working.
        if ($fresh && (string) $params->get('secret', '') === '') {
            $params->set('secret', bin2hex(random_bytes(20)));
        }

        if ((int) $params->get('catid', 0) < 1) {
            $params->set('catid', $this->blogCategory($db));
        }

        if ((int) $params->get('author', 0) < 1) {
            $user = Factory::getApplication()->getIdentity();
            $params->set('author', $user ? (int) $user->id : 0);
        }

        if ($params->get('state', null) === null) {
            $params->set('state', 1);
        }

        if ($params->get('copy_image', null) === null) {
            $params->set('copy_image', 1);
        }

        $id      = (int) $row->extension_id;
        $encoded = $params->toString();
        $update  = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->set($db->quoteName('ordering') . ' = -1')
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('extension_id') . ' = :id')
            ->bind(':params', $encoded)
            ->bind(':id', $id, ParameterType::INTEGER);
        $db->setQuery($update)->execute();

        $language = Factory::getApplication()->getLanguage();
        $language->load('plg_system_growganic', JPATH_ADMINISTRATOR);

        $address  = rtrim(Uri::root(), '/') . '/?growganic=1&key=' . $params->get('key');
        $category = $this->categoryTitle($db, (int) $params->get('catid', 0));

        $review = (int) $params->get('state', 1) === 0;
        $box    = '<div style="max-width:760px;padding:20px 24px;border:1px solid #cfe3d8;border-radius:10px;background:#f6fbf8;font-size:16px;line-height:1.55">';
        $where  = '<p style="margin:0;color:#555;font-size:14px">'
            . Text::sprintf($review ? 'PLG_SYSTEM_GROWGANIC_DONE_CATEGORY_REVIEW' : 'PLG_SYSTEM_GROWGANIC_DONE_CATEGORY', htmlspecialchars($category, ENT_QUOTES, 'UTF-8'))
            . '</p>';

        // The package was made for this site: GrowGanic already knows the address, nothing is copied.
        if ($ours) {
            echo $box
                . '<h2 style="margin:0 0 12px;font-size:22px">' . Text::_('PLG_SYSTEM_GROWGANIC_READY_TITLE') . '</h2>'
                . '<p style="margin:0 0 16px">' . Text::_('PLG_SYSTEM_GROWGANIC_READY_NEXT') . '</p>'
                . $where
                . '</div>';

            return true;
        }

        $input  = static function (string $value): string {
            return '<p style="margin:0 0 16px"><input type="text" readonly value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8')
                . '" onclick="this.select()" style="width:100%;padding:12px;font-size:15px;border:1px solid #9fc5b1;border-radius:8px;background:#fff"></p>';
        };
        $secret = (string) $params->get('secret', '');

        echo $box
            . '<h2 style="margin:0 0 12px;font-size:22px">' . Text::_('PLG_SYSTEM_GROWGANIC_DONE_TITLE') . '</h2>'
            . '<p style="margin:0 0 8px"><strong>1.</strong> ' . Text::_('PLG_SYSTEM_GROWGANIC_DONE_COPY') . '</p>'
            . $input($address)
            . ($secret !== ''
                ? '<p style="margin:0 0 8px"><strong>2.</strong> ' . Text::_('PLG_SYSTEM_GROWGANIC_DONE_SECRET') . '</p>' . $input($secret)
                . '<p style="margin:0 0 16px"><strong>3.</strong> ' . Text::_('PLG_SYSTEM_GROWGANIC_DONE_PASTE') . '</p>'
                : '<p style="margin:0 0 16px"><strong>2.</strong> ' . Text::_('PLG_SYSTEM_GROWGANIC_DONE_PASTE_KEY_ONLY') . '</p>')
            . $where
            . '</div>';

        return true;
    }

    /** The category the site's blog lives in: one called blog (or its like) when there is one, else the fullest. */
    private function blogCategory(DatabaseInterface $db): int
    {
        $query = $db->getQuery(true)
            ->select([$db->quoteName('c.id'), $db->quoteName('c.alias'), 'COUNT(' . $db->quoteName('a.id') . ') AS ' . $db->quoteName('articles')])
            ->from($db->quoteName('#__categories', 'c'))
            ->join('LEFT', $db->quoteName('#__content', 'a') . ' ON ' . $db->quoteName('a.catid') . ' = ' . $db->quoteName('c.id') . ' AND ' . $db->quoteName('a.state') . ' = 1')
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('c.published') . ' = 1')
            ->group([$db->quoteName('c.id'), $db->quoteName('c.alias')])
            ->order($db->quoteName('articles') . ' DESC, ' . $db->quoteName('c.id') . ' ASC');
        $db->setQuery($query);
        $rows = $db->loadObjectList() ?: [];

        foreach ($rows as $row) {
            if (preg_match('/blog|article|actualit|news|journal|magazine|conseil/i', (string) $row->alias)) {
                return (int) $row->id;
            }
        }

        return $rows ? (int) $rows[0]->id : 0;
    }

    private function categoryTitle(DatabaseInterface $db, int $id): string
    {
        if ($id < 1) {
            return '';
        }

        $query = $db->getQuery(true)
            ->select($db->quoteName('title'))
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $db->setQuery($query, 0, 1);

        return (string) $db->loadResult();
    }
}
