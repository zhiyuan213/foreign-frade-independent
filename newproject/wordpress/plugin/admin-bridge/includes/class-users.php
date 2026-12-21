<?php
namespace OZAB;

final class Users {
    public const META_DISABLED = 'ozab_disabled';

    private static bool $applyingRemote = false;
    private static int $remoteDepth = 0;

    public static function beginRemote(): void {
        self::$remoteDepth++;
        self::$applyingRemote = true;
    }

    public static function endRemote(): void {
        self::$remoteDepth = max(0, self::$remoteDepth - 1);
        if (self::$remoteDepth === 0) {
            self::$applyingRemote = false;
        }
    }

    public static function isApplyingRemote(): bool {
        return self::$applyingRemote;
    }

    public static function emailConflict(string $userLogin, string $email, ?string $ownerLogin): ?string {
        if ($ownerLogin === null || $ownerLogin === '' || strcasecmp($ownerLogin, $userLogin) === 0) {
            return null;
        }
        return 'email_taken';
    }

    public static function deleteOutcome(bool $hasContent): string {
        return $hasContent ? 'disable' : 'delete';
    }

    /** @param list<string> $roles @param array<string,mixed> $registered */
    public static function filterRoles(array $roles, array $registered): array {
        $out = [];
        foreach ($roles as $role) {
            if (isset($registered[$role])) {
                $out[] = $role;
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public static function demoteRoles(): array {
        return ['customer'];
    }

    public static function boot(): void {
        if (!function_exists('add_filter')) {
            return;
        }
        add_filter('wp_authenticate_user', [self::class, 'blockDisabled'], 10, 2);
        add_filter('authenticate', [self::class, 'blockDisabledAuthenticate'], 30, 3);
        add_filter('user_row_actions', [self::class, 'rowActions'], 10, 2);
        add_action('admin_post_ozab_toggle_disabled', [self::class, 'toggleDisabled']);
    }

    /** @param \WP_User|\WP_Error $user */
    public static function blockDisabled($user, $password) {
        if ($user instanceof \WP_User && self::disabledAuthCode(self::isDisabled((int) $user->ID)) !== null) {
            return new \WP_Error('ozab_disabled', '此账号已停用。');
        }
        return $user;
    }

    /** @param \WP_User|\WP_Error|null $user */
    public static function blockDisabledAuthenticate($user, $username, $password) {
        if ($user instanceof \WP_User && self::disabledAuthCode(self::isDisabled((int) $user->ID)) !== null) {
            return new \WP_Error('ozab_disabled', '此账号已停用。');
        }
        return $user;
    }

    public static function isDisabled(int $userId): bool {
        return (string) get_user_meta($userId, self::META_DISABLED, true) === '1';
    }

    /** Pure helper for auth gate tests. */
    public static function disabledAuthCode(bool $disabled): ?string {
        return $disabled ? 'ozab_disabled' : null;
    }

    /** @return 'upsert'|'demote'|null */
    public static function shouldPushRoleChange(bool $wasStaff, bool $isStaff): ?string {
        if (!$wasStaff && !$isStaff) {
            return null;
        }
        if ($wasStaff && !$isStaff) {
            return 'demote';
        }
        return 'upsert';
    }

    public static function setDisabled(int $userId, bool $disabled, bool $push = true): void {
        if ($disabled) {
            update_user_meta($userId, self::META_DISABLED, '1');
            $sessions = \WP_Session_Tokens::get_instance($userId);
            $sessions->destroy_all();
        } else {
            delete_user_meta($userId, self::META_DISABLED);
        }
        if ($push && !self::isApplyingRemote() && class_exists(Sync::class)) {
            Sync::pushUser($userId, 'upsert');
        }
    }

    public static function rowActions(array $actions, \WP_User $user): array {
        if (!current_user_can('edit_users') || !Eligibility::isStaff($user) || (int) $user->ID === get_current_user_id()) {
            return $actions;
        }
        $disabled = self::isDisabled((int) $user->ID);
        $url = wp_nonce_url(admin_url('admin-post.php?action=ozab_toggle_disabled&user_id=' . (int) $user->ID . '&disabled=' . ($disabled ? '0' : '1')), 'ozab_toggle_' . $user->ID);
        $actions['ozab_disabled'] = '<a href="' . esc_url($url) . '">' . ($disabled ? '启用（跨站）' : '停用（跨站）') . '</a>';
        return $actions;
    }

    public static function toggleDisabled(): void {
        if (!current_user_can('edit_users')) {
            wp_die('无权限');
        }
        $id = absint($_GET['user_id'] ?? 0);
        check_admin_referer('ozab_toggle_' . $id);
        self::setDisabled($id, ($_GET['disabled'] ?? '') === '1', true);
        wp_safe_redirect(admin_url('users.php'));
        exit;
    }

    public static function hasAuthoredContent(int $userId): bool {
        $q = new \WP_Query([
            'author' => $userId,
            'post_type' => ['post', 'page', 'product'],
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'suppress_filters' => true,
        ]);
        return $q->have_posts();
    }

    /**
     * @param array{user_login:string,user_email?:string,display_name?:string,user_pass?:string,roles?:list<string>,disabled?:bool,action:string} $payload
     * @return array{ok:bool,status:int,message:string,outcome?:string}
     */
    public static function applyRemote(array $payload): array {
        $login = sanitize_user((string) ($payload['user_login'] ?? ''), true);
        if ($login === '') {
            return ['ok' => false, 'status' => 400, 'message' => 'user_login required'];
        }
        $action = (string) ($payload['action'] ?? 'upsert');
        self::beginRemote();
        try {
            if ($action === 'delete') {
                $result = self::applyDelete($login);
            } elseif ($action === 'demote') {
                $result = self::applyDemote($login);
            } else {
                $result = self::applyUpsert($login, $payload);
            }
            if ($result['ok'] && class_exists(Sync::class)) {
                Sync::invalidatePending($login);
            }
            return $result;
        } finally {
            self::endRemote();
        }
    }

    /** @param array<string,mixed> $payload */
    private static function applyUpsert(string $login, array $payload): array {
        $email = sanitize_email((string) ($payload['user_email'] ?? ''));
        if ($email !== '') {
            $ownerId = email_exists($email);
            $ownerLogin = $ownerId ? get_userdata((int) $ownerId)->user_login : null;
            if (self::emailConflict($login, $email, $ownerLogin) !== null) {
                if (class_exists(Alerts::class)) {
                    Alerts::add('同步失败：邮箱 ' . $email . ' 已被用户 ' . $ownerLogin . ' 占用（目标登录名 ' . $login . '）。');
                }
                return ['ok' => false, 'status' => 409, 'message' => 'email_taken'];
            }
        }
        $user = get_user_by('login', $login);
        $rolesIn = is_array($payload['roles'] ?? null) ? $payload['roles'] : [];
        global $wp_roles;
        $registered = ($wp_roles instanceof \WP_Roles) ? $wp_roles->roles : [];
        $roles = self::filterRoles(array_map('strval', $rolesIn), $registered);
        if ($rolesIn && !$roles && class_exists(Alerts::class)) {
            Alerts::add('角色同步跳过：对端无匹配角色（用户 ' . $login . '）。');
        }

        if (!$user) {
            $uid = wp_insert_user([
                'user_login' => $login,
                'user_email' => $email !== '' ? $email : $login . '@ozab.invalid',
                'user_pass' => wp_generate_password(24),
                'display_name' => (string) ($payload['display_name'] ?? $login),
                'role' => $roles[0] ?? 'subscriber',
            ]);
            if (is_wp_error($uid)) {
                return ['ok' => false, 'status' => 500, 'message' => $uid->get_error_message()];
            }
            $user = get_userdata((int) $uid);
        } else {
            $update = ['ID' => $user->ID];
            if ($email !== '') {
                $update['user_email'] = $email;
            }
            if (isset($payload['display_name'])) {
                $update['display_name'] = (string) $payload['display_name'];
            }
            $r = wp_update_user($update);
            if (is_wp_error($r)) {
                return ['ok' => false, 'status' => 500, 'message' => $r->get_error_message()];
            }
            $user = get_userdata((int) $user->ID);
        }

        if (!empty($payload['user_pass']) && is_string($payload['user_pass'])) {
            self::setPasswordHash((int) $user->ID, $payload['user_pass']);
        }
        if ($roles) {
            $user->set_role($roles[0]);
            for ($i = 1, $n = count($roles); $i < $n; $i++) {
                $user->add_role($roles[$i]);
            }
        }
        self::setDisabled((int) $user->ID, !empty($payload['disabled']), false);
        return ['ok' => true, 'status' => 200, 'message' => 'upserted'];
    }

    private static function applyDelete(string $login): array {
        $user = get_user_by('login', $login);
        if (!$user) {
            return ['ok' => true, 'status' => 200, 'message' => 'absent'];
        }
        if (self::deleteOutcome(self::hasAuthoredContent((int) $user->ID)) === 'disable') {
            self::setDisabled((int) $user->ID, true, false);
            if (class_exists(Alerts::class)) {
                Alerts::add('删除改为停用：用户 ' . $login . ' 在对端仍有署名内容。');
            }
            return ['ok' => true, 'status' => 200, 'message' => 'disabled_instead', 'outcome' => 'disable'];
        }
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user((int) $user->ID);
        return ['ok' => true, 'status' => 200, 'message' => 'deleted', 'outcome' => 'delete'];
    }

    private static function applyDemote(string $login): array {
        $user = get_user_by('login', $login);
        if (!$user) {
            return ['ok' => true, 'status' => 200, 'message' => 'absent'];
        }
        $user->set_role(self::demoteRoles()[0]);
        delete_user_meta((int) $user->ID, self::META_DISABLED);
        $sessions = \WP_Session_Tokens::get_instance((int) $user->ID);
        $sessions->destroy_all();
        return ['ok' => true, 'status' => 200, 'message' => 'demoted'];
    }

    public static function setPasswordHash(int $userId, string $hash): void {
        global $wpdb;
        $wpdb->update($wpdb->users, ['user_pass' => $hash], ['ID' => $userId]);
        clean_user_cache($userId);
        $sessions = \WP_Session_Tokens::get_instance($userId);
        $sessions->destroy_all();
    }

    /** @return array{user_login:string,user_email:string,display_name:string,user_pass:string,roles:list<string>,disabled:bool,action:string,origin_site_id:string,event_id:string} */
    public static function payloadFromUser(\WP_User $user, string $action): array {
        global $wpdb;
        $hash = (string) $wpdb->get_var($wpdb->prepare("SELECT user_pass FROM {$wpdb->users} WHERE ID=%d", $user->ID));
        return [
            'user_login' => $user->user_login,
            'user_email' => $user->user_email,
            'display_name' => $user->display_name,
            'user_pass' => $hash,
            'roles' => array_values($user->roles),
            'disabled' => self::isDisabled((int) $user->ID),
            'action' => $action,
            'origin_site_id' => Settings::get('site_id'),
            'event_id' => bin2hex(random_bytes(16)),
        ];
    }
}
