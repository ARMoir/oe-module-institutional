<?php

/**
 * src/Core/Service/AclGuard.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Core\Service;

final class AclGuard
{
    public static function check(string $section, string $acl, string|array $access = ''): bool
    {
        if (!class_exists('OpenEMR\Common\Acl\AclMain')) {
            return false;
        }
        return (bool)\OpenEMR\Common\Acl\AclMain::aclCheckCore($section, $acl, '', $access);
    }

    public static function requireSection(string $section, string $acl, string|array $access = ''): void
    {
        if (!self::check($section, $acl, $access)) {
            http_response_code(403);
            die(function_exists('xlt') ? xlt('Access denied') : 'Access denied');
        }
    }

    public static function requirePatients(): void
    {
        self::requireSection('patients', 'med');
    }

    public static function requireAdmin(): void
    {
        self::requireSection('admin', 'users');
    }
}



