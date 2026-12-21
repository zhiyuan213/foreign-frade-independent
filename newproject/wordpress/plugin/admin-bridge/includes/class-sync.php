<?php
namespace OZAB;

defined('ABSPATH') || exit;

final class Sync {
    public static function boot(): void {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('user_register', [self::class, 'onRegister'], 20, 1);
        add_action('profile_update', [self::class, 'onProfile'], 20, 2);
        add_action('after_password_reset', [self::class, 'onPasswordReset'], 20, 1);
        add_action('set_user_role', [self::class, 'onRole'], 20, 3);
        add_action('add_user_role', [self::class, 'onRoleTouch'], 20, 2);
        add_action('remove_user_role', [self::class, 'onRoleTouch'], 20, 2);
        add_action('delete_user', [self::class, 'onDelete'], 5, 1);
        add_action('ozab_sync_retry', [self::class, 'retry'], 10, 2);
        add_action('action_scheduler_init', static function () {
            // no recurring tick required; retries are one-off
        });
    }

    public static function routes(): void {
        register_rest_route('ozab/v1', '/users', [
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => [self::class, 'restUsers'],
        ]);
    }

    public static function restUsers(\WP_REST_Request $request) {
        if (!Transport::verifyRequest($request, '/users')) {
            return new \WP_REST_Response(['error' => 'unauthorized'], 401);
        }
        $payload = json_decode($request->get_body(), true);
        if (!is_array($payload)) {
            return new \WP_REST_Response(['error' => 'bad_json'], 400);
        }
        $result = Users::applyRemote($payload);
        return new \WP_REST_Response($result, $result['status']);
    }

    public static function onRegister(int $userId): void {
        if (Users::isApplyingRemote() || !Settings::ready()) {
            return;
        }
        $user = get_userdata($userId);
        if (!$user || !Eligibility::isStaff($user)) {
            return;
        }
        self::pushUser($userId, 'upsert', true);
    }

    public static function onProfile(int $userId, $oldUser = null): void {
        if (Users::isApplyingRemote() || !Settings::ready()) {
            return;
        }
        $user = get_userdata($userId);
        if (!$user) {
            return;
        }
        $wasStaff = $oldUser instanceof \WP_User && Eligibility::isStaff($oldUser);
        $isStaff = Eligibility::isStaff($user);
        if (!$wasStaff && !$isStaff) {
            return;
        }
        if ($wasStaff && !$isStaff) {
            self::pushUser($userId, 'demote');
            return;
        }
        self::pushUser($userId, 'upsert');
    }

    public static function onPasswordReset(\WP_User $user): void {
        if (Users::isApplyingRemote() || !Settings::ready() || !Eligibility::isStaff($user)) {
            return;
        }
        self::pushUser((int) $user->ID, 'upsert');
    }

    public static function onRole(int $userId, string $role, array $oldRoles): void {
        if (Users::isApplyingRemote() || !Settings::ready()) {
            return;
        }
        $user = get_userdata($userId);
        if (!$user) {
            return;
        }
        $wasStaff = false;
        foreach ($oldRoles as $old) {
            $roleObj = get_role((string) $old);
            if ($roleObj && Eligibility::capsAreStaff($roleObj->capabilities)) {
                $wasStaff = true;
                break;
            }
        }
        $action = Users::shouldPushRoleChange($wasStaff, Eligibility::isStaff($user));
        if ($action === null) {
            return;
        }
        self::pushUser($userId, $action);
    }

    public static function onRoleTouch($userId, string $role = ''): void {
        // The removed role is no longer present on the re-read user.
        $userId = (int) $userId;
        if (Users::isApplyingRemote() || !Settings::ready()) {
            return;
        }
        $user = get_userdata($userId);
        if (!$user) {
            return;
        }
        if (Eligibility::isStaff($user)) {
            self::pushUser($userId, 'upsert');
            return;
        }
         $removedRole = current_filter() === 'remove_user_role' ? get_role($role) : null;
        if (Users::isDisabled($userId) || ($removedRole && Eligibility::capsAreStaff($removedRole->capabilities))) {
            self::pushUser($userId, 'demote');
        }
        // Never demote-push never-staff customers.
    }

    public static function onDelete(int $userId): void {
        if (Users::isApplyingRemote() || !Settings::ready()) {
            return;
        }
        $user = get_userdata($userId);
        if (!$user) {
            return;
        }
        // Only sync delete for staff (or was identifiable as sync target)
        if (!Eligibility::isStaff($user) && !Users::isDisabled($userId)) {
            return;
        }
        $payload = Users::payloadFromUser($user, 'delete');
        self::recordPending($payload);
        $res = Transport::post('/users', $payload, 5);
        if (!$res['ok']) {
            Alerts::add('删除同步失败：' . $user->user_login . ' ' . ($res['error'] ?? $res['code']));
            self::scheduleRetry($payload);
        }
    }

    public static function pushUser(int $userId, string $action, bool $await = false): void {
        $user = get_userdata($userId);
        if (!$user) {
            return;
        }
        if ($action === 'upsert' && !Eligibility::isStaff($user) && !Users::isDisabled($userId)) {
            $action = 'demote';
        }
        $payload = Users::payloadFromUser($user, $action);
        self::recordPending($payload);
        $timeout = $await ? 5 : 8;
        $res = Transport::post('/users', $payload, $timeout);
        if (!$res['ok']) {
            Alerts::add('用户同步失败：' . $user->user_login . ' action=' . $action . ' ' . ($res['error'] ?? ('HTTP ' . $res['code'])));
            self::scheduleRetry($payload);
        }
    }

    public static function pushAllStaff(): void {
        $page = 1;
        do {
            $users = get_users([
                'fields' => 'all',
                'number' => 50,
                'paged' => $page,
                'orderby' => 'ID',
                'order' => 'ASC',
            ]);
            if (!$users) {
                break;
            }
            foreach ($users as $user) {
                if ($user instanceof \WP_User && Eligibility::isStaff($user)) {
                    self::pushUser((int) $user->ID, 'upsert');
                }
            }
            $page++;
        } while (count($users) === 50 && $page <= 40);
    }

    // Options survive user deletion; a tombstone prevents delayed jobs recreating users.
    private static function pendingKey(string $login): string {
        return 'ozab_pending_' . hash('sha256', strtolower($login));
    }

    private static function recordPending(array $payload): void {
        update_option(self::pendingKey((string) $payload['user_login']), (string) $payload['event_id'], false);
    }

    public static function invalidatePending(string $login): void {
        update_option(self::pendingKey($login), bin2hex(random_bytes(16)), false);
    }

    /** @param array<string,mixed> $payload */
    private static function scheduleRetry(array $payload): void {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + 60, 'ozab_sync_retry', [$payload, 1], 'ozab');
            return;
        }
        wp_schedule_single_event(time() + 60, 'ozab_sync_retry', [$payload, 1]);
    }

    /** @param array<string,mixed> $payload */
    public static function retry(array $payload, int $attempt = 1): void {
        $event = (string) ($payload['event_id'] ?? '');
        $login = (string) ($payload['user_login'] ?? '');
        // Legacy jobs without a recorded token cannot safely replay snapshots.
        if ($event === '' || $login === '' || get_option(self::pendingKey($login), '') !== $event) {
            return;
        }
        if (!Settings::ready() || $attempt > 8) {
            Alerts::add('用户同步放弃重试：' . ($payload['user_login'] ?? '?'));
            return;
        }
        $res = Transport::post('/users', $payload, 8);
        if ($res['ok']) {
            return;
        }
        $delay = min(3600, 60 * (2 ** max(0, $attempt - 1)));
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay, 'ozab_sync_retry', [$payload, $attempt + 1], 'ozab');
        } else {
            wp_schedule_single_event(time() + $delay, 'ozab_sync_retry', [$payload, $attempt + 1]);
        }
    }
}
