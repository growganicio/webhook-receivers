<?php
/**
 * GrowGanic for XenForo
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 * https://github.com/growganicio/webhook-receivers
 */

namespace GrowGanic\Publisher;

/**
 * Runs at the start of every public page and returns at once, unless the request carries
 * ?growganic=1: only then is the receiver loaded. Kept this small on purpose, because XenForo
 * loads it on every request.
 */
class Listener
{
    public static function appPubStartEnd($app)
    {
        if (!isset($_GET['growganic'])) {
            return;
        }

        Receiver::handle($app);
    }
}
