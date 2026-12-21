<?php
namespace OZAB;

final class Eligibility {
    private const CAPS = ['edit_posts', 'manage_woocommerce', 'list_users'];

    public static function capsAreStaff(array $allcaps): bool {
        foreach (self::CAPS as $cap) {
            if (!empty($allcaps[$cap])) {
                return true;
            }
        }
        return false;
    }

    public static function isStaff(\WP_User $user): bool {
        foreach (self::CAPS as $cap) {
            if ($user->has_cap($cap)) {
                return true;
            }
        }
        return false;
    }
}
