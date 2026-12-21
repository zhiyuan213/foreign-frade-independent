<?php
namespace OZPB;
defined('ABSPATH') || exit;

/** Source-side receiver identities. Connection snapshots are immutable. */
final class Sites {
    public const OPTION = 'ozpb_receiver_sites';
    public static function all(): array { return (array) get_option(self::OPTION, []); }
    public static function active(): bool { return Settings::role() === 'source' && (bool) self::all(); }
    private static function key(): string {
        if (!function_exists('sodium_crypto_secretbox')) throw new \RuntimeException('多站连接需要 sodium 扩展。');
        return hash('sha256', 'ozpb-sites-v1|' . wp_salt('auth'), true);
    }
    public static function seal(array $value): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox(wp_json_encode($value), $nonce, self::key()));
    }
    public static function open(string $value): array {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 40) throw new \RuntimeException('收款站凭证损坏。');
        $plain = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), self::key());
        $data = $plain === false ? null : json_decode($plain, true);
        if (!is_array($data)) throw new \RuntimeException('收款站凭证无法解密，请恢复原 WordPress AUTH 盐及数据库备份。');
        return $data;
    }
    public static function url(string $url): string {
        $url = rtrim(trim($url), '/'); $p = wp_parse_url($url);
        if (!$p || empty($p['host']) || !in_array($p['scheme'] ?? '', Settings::production() ? ['https'] : ['http','https'], true)
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || !empty($p['path'])) {
            throw new \InvalidArgumentException('请输入站点根地址；生产环境必须使用 HTTPS。');
        }
        return strtolower($p['scheme'].'://'.$p['host']) . (isset($p['port']) ? ':'.$p['port'] : '');
    }
    public static function migrate(): void {
        if (Settings::role() !== 'source') return;
        Storage::locked('receiver-sites', static function () {
            if (self::all()) return;
            $s = get_option('ozpb_settings', []);
            if (empty($s['peer']) || strlen($s['secret'] ?? '') < 32 || empty($s['source'])) return;
            self::persist(['legacy'=>['id'=>'legacy','name'=>'B1（原收款站）','version'=>1,'enabled'=>true,'weight'=>1,
                'connection'=>self::seal(['peer'=>self::url($s['peer']),'secret'=>$s['secret'],'source'=>$s['source'],'mode'=>$s['mode'] ?? 'sandbox']),
                'capabilities'=>[],'checked_at'=>0,'last_error'=>'']]);
            update_option('ozpb_site_routing', ['mode'=>'manual','default'=>'legacy'], false);
        });
    }
    private static function persist(array $sites): void {
        if (!update_option(self::OPTION, $sites, false) && self::all() !== $sites) throw new \RuntimeException('收款站配置保存失败。');
    }
    public static function connection(string $id): array {
        $site = self::all()[$id] ?? null;
        if (!$site) throw new \RuntimeException('原收款站不存在，请恢复配置，不能改发其他站点。');
        return self::open($site['connection']) + ['id'=>$id,'version'=>(int)$site['version']];
    }
    public static function routing(): array { return (array) get_option('ozpb_site_routing', ['mode'=>'manual','default'=>'legacy']); }
    public static function setRouting(string $mode, string $default): void {
        Storage::locked('receiver-sites', static function () use ($mode, $default) {
            if (!in_array($mode, ['manual','auto'], true) || !isset(self::all()[$default])) throw new \InvalidArgumentException('分配模式或默认站点无效。');
            if ($mode === 'manual' && empty(self::all()[$default]['enabled'])) throw new \InvalidArgumentException('默认站点已暂停，请先检测并启用。');
            update_option('ozpb_site_routing', ['mode'=>$mode,'default'=>$default], false);
        });
    }
    public static function update(string $id, string $name, int $weight, bool $enabled): void {
        if ($weight < 1 || $weight > 10000 || trim($name) === '') throw new \InvalidArgumentException('名称不能为空，权重须为 1–10000 的整数。');
        Storage::locked('receiver-sites', static function () use ($id, $name, $weight, $enabled) {
            $sites = self::all(); if (!isset($sites[$id])) throw new \InvalidArgumentException('站点不存在。');
            if ($enabled && (empty($sites[$id]['capabilities']['methods']) || $sites[$id]['checked_at'] < time()-300 || $sites[$id]['last_error'])) throw new \RuntimeException('请先检测连接及支付配置，再启用。');
            $sites[$id]['name'] = sanitize_text_field($name); $sites[$id]['weight'] = $weight; $sites[$id]['enabled'] = $enabled;
            self::persist($sites);
        });
    }
    public static function add(string $name, string $url, string $code): string {
        if (Settings::role() !== 'source') throw new \RuntimeException('仅 A 站可添加收款站。');
        self::migrate(); $url = self::url($url);
        if (trim($name) === '' || !preg_match('/^[a-f0-9]{64}$/D', $code)) throw new \InvalidArgumentException('名称或配对码无效。');
        $s = get_option('ozpb_settings', []);
        $request = ['source'=>$s['source'] ?? '', 'peer'=>self::url(home_url('/')), 'mode'=>$s['mode'] ?? 'sandbox'];
        $result = SitePairing::exchange($url, $code, $request);
        if (!preg_match('/^[a-f0-9]{24}$/D', $result['id'] ?? '') || strlen($result['secret'] ?? '') < 32 || ($result['source'] ?? '') !== $request['source'] || ($result['mode'] ?? '') !== $request['mode']) throw new \RuntimeException('配对返回的站点身份无效。');
        $id = $result['id'];
        Storage::locked('receiver-sites', static function () use ($id,$name,$url,$result,$request) {
            $sites = self::all();
            if (isset($sites[$id])) {
                $old = self::connection($id);
                if ($old['peer'] === $url && hash_equals($old['secret'], $result['secret'])) return; // Lost response retry.
                throw new \RuntimeException('站点身份已存在，不可覆盖历史连接。');
            }
            if (count($sites) >= 20) throw new \RuntimeException('最多配置 20 个收款站。');
            foreach ($sites as $other) { $c = self::open($other['connection']); if ($c['peer'] === $url || hash_equals($c['secret'], $result['secret'])) throw new \RuntimeException('域名或连接凭证已被其他站点使用。'); }
            $sites[$id] = ['id'=>$id,'name'=>sanitize_text_field($name),'version'=>1,'enabled'=>false,'weight'=>1,
                'connection'=>self::seal(['peer'=>$url,'secret'=>$result['secret'],'source'=>$request['source'],'mode'=>$request['mode']]),'capabilities'=>[],'checked_at'=>0,'last_error'=>''];
            self::persist($sites);
            if (count($sites) === 1) update_option('ozpb_site_routing', ['mode'=>'manual','default'=>$id], false);
        });
        return $id;
    }
    public static function check(string $id): array {
        $connection = self::connection($id); $caps = []; $error = '';
        try {
            $caps = Transport::using($connection, static fn()=>Transport::request('GET','/node/capabilities',null,'',5));
            if (($caps['protocol'] ?? 0) !== 1 || ($caps['source'] ?? '') !== $connection['source'] || ($caps['mode'] ?? '') !== $connection['mode']
                || !is_array($caps['methods'] ?? null) || !is_array($caps['currencies'] ?? null) || !is_array($caps['products'] ?? null)
                || count($caps['products']) > 10000 || array_diff($caps['methods'], ['ozpb','oz_flypay']) || array_diff($caps['currencies'], Protocol::CURRENCIES)) throw new \RuntimeException('收款站身份、版本或环境不匹配。');
            foreach ($caps['products'] as $key) if (!is_string($key) || !preg_match('/^[1-9][0-9]*:[0-9]+$/D',$key)) throw new \RuntimeException('商品映射能力格式无效。');
        } catch (\Throwable $e) { $error = '连接或配置检测失败，请检查 B 站插件、来源、环境和收款配置。'; }
        Storage::locked('receiver-sites', static function () use ($id,$caps,$error) {
            $sites=self::all(); if (!isset($sites[$id])) throw new \RuntimeException('站点不存在。');
            $sites[$id]['capabilities'] = $error ? [] : $caps; $sites[$id]['checked_at']=time(); $sites[$id]['last_error']=$error; self::persist($sites);
        });
        if ($error) throw new \RuntimeException($error);
        return $caps;
    }
    public static function eligible(array $site, array $connection, string $mode, string $method, string $currency, array $products): bool {
        $c=$site['capabilities'] ?? [];
        return !empty($site['enabled']) && empty($site['last_error']) && $connection['mode'] === $mode && ($c['mode'] ?? '') === $mode
            && in_array($method, $c['methods'] ?? [], true) && in_array($currency, $c['currencies'] ?? [], true) && !array_diff($products, $c['products'] ?? []);
    }
    public static function weighted(array $candidates, ?int $ticket=null): string {
        $total=array_sum(array_column($candidates,'weight'));
        if (!$candidates || $total < 1) throw new \RuntimeException('没有可用的收款站。');
        $ticket=$ticket ?? random_int(1,$total);
        if ($ticket<1 || $ticket>$total) throw new \InvalidArgumentException('分配值无效。');
        foreach ($candidates as $id=>$site) { $ticket-=$site['weight']; if($ticket<=0)return (string)$id; }
        throw new \LogicException('收款站权重无效。');
    }
    /** Must be called under the source order lock, before any external create. */
    public static function bind(\WC_Order $order): ?array {
        if (!self::active()) return null;
        if ($order->get_meta('_ozpb_site_id') || $order->get_meta('_ozpb_bridge_id') || $order->get_meta('_ozfly_bridge_id')) return self::forOrder($order);
        $route=self::routing(); $candidates=[];
        $products=[]; foreach($order->get_items() as $item)$products[]=$item->get_product_id().':'.$item->get_variation_id();
        foreach (self::all() as $id=>$site) {
            if (empty($site['enabled']) || ($route['mode']==='manual' && $id!==$route['default'])) continue;
            // A read-only fresh preflight cannot create or charge a payment.
            try { self::check((string)$id); } catch (\Throwable $e) { continue; }
            $site=self::all()[$id];$connection=self::connection((string)$id);
            if (self::eligible($site,$connection,Settings::get('mode','sandbox'),$order->get_payment_method(),$order->get_currency(),$products)) $candidates[$id]=$site;
        }
        $id=self::weighted($candidates);
        // Recheck pause/routing under the registry lock before persisting the binding.
        return Storage::locked('receiver-sites', static function () use ($order,$id,$route) {
            $site=self::all()[$id]??[];
            if (empty($site['enabled']) || self::routing()!==$route) throw new \RuntimeException('收款分配已更新，请重试。');
            $connection = self::connection($id);
            $order->update_meta_data('_ozpb_site_snapshot', ['id'=>$id,'name'=>(string)$site['name'],'url'=>$connection['peer']]);
            $order->update_meta_data('_ozpb_site_id',$id); $order->update_meta_data('_ozpb_site_version',1); $order->update_meta_data('_ozpb_site_gateway',$order->get_payment_method()); $order->save();
            return self::connection($id);
        });
    }
    public static function forOrder(\WC_Order $order): ?array {
        if (!self::active()) return null;
        $id=(string)$order->get_meta('_ozpb_site_id');
        if ($id==='') {
            if (!$order->get_meta('_ozpb_bridge_id') && !$order->get_meta('_ozfly_bridge_id')) throw new \RuntimeException('订单尚未绑定收款站。');
            $id='legacy'; // Never use the current default for pre-upgrade orders.
        }
        $gateway=(string)$order->get_meta('_ozpb_site_gateway');
        if($gateway!=='' && $gateway!==$order->get_payment_method())throw new \RuntimeException('原支付尚未解除，不能切换支付方式。');
        $c=self::connection($id); $version=(int)$order->get_meta('_ozpb_site_version');
        if ($version && $version!==$c['version']) throw new \RuntimeException('原连接版本不可用。');
        return $c;
    }
    public static function assertOrder(\WC_Order $order): void {
        if (!self::active()) return;
        $expected=self::forOrder($order); $actual=Transport::connection();
        if (!$actual || $actual['id']!==$expected['id'] || $actual['version']!==$expected['version']) throw new \InvalidArgumentException('付款通知来自其他收款站。');
    }
    /** Called only after the source has validated and applied a payment receipt. */
    public static function recordPayment(\WC_Order $order): void {
        if (!$order->is_paid() || $order->get_meta('_ozpb_paid_site_id')) return;
        $connection = self::forOrder($order);
        if (!$connection || empty($connection['id'])) return;
        $id = (string) $connection['id'];
        $snapshot = $order->get_meta('_ozpb_site_snapshot');
        if (!is_array($snapshot) || ($snapshot['id'] ?? '') !== $id) {
            $snapshot = ['id'=>$id, 'name'=>(string)(self::all()[$id]['name'] ?? $id), 'url'=>$connection['peer']];
        }
        $order->update_meta_data('_ozpb_paid_site_id', $id);
        $order->update_meta_data('_ozpb_paid_site_name', $snapshot['name']);
        $order->update_meta_data('_ozpb_paid_site_url', $snapshot['url']);
        $order->update_meta_data('_ozpb_paid_site_gateway', $order->get_payment_method());
        $order->update_meta_data('_ozpb_paid_site_recorded_at', gmdate('c'));
        $order->save();
    }
    /** Safe reporting data from the authenticated, validated payment receipt. */
    public static function recordPayPalConfig(\WC_Order $order, array $event): void {
        if (!$order->is_paid() || $order->get_meta('_ozpb_paid_config_id') || $order->get_payment_method() !== 'ozpb') return;
        $c = $event['payment_config'] ?? null;
        if (!is_array($c) || !is_string($c['id'] ?? null) || !preg_match('/^[a-z0-9_-]{1,40}$/D', $c['id'])
            || !is_int($c['version'] ?? null) || $c['version'] < 1
            || !in_array($c['type'] ?? '', ['api','email'], true) || !in_array($c['mode'] ?? '', ['live','sandbox'], true)) return;
        $site = (string)$order->get_meta('_ozpb_paid_site_id');
        if ($site === '') return; // Do not guess historical ownership from current routing.
        $order->update_meta_data('_ozpb_paid_config_id', $c['id']);
        $order->update_meta_data('_ozpb_paid_config_version', $c['version']);
        $order->update_meta_data('_ozpb_paid_config_name', sanitize_text_field((string)($c['name'] ?? $c['id'])));
        $order->update_meta_data('_ozpb_paid_config_type', $c['type']);
        $order->update_meta_data('_ozpb_paid_config_mode', $c['mode']);
        $order->update_meta_data('_ozpb_paid_config_label', $site . ' / PP-' . $c['id'] . ' / v' . $c['version'] . ' / ' . $c['mode']);
        $order->save();
    }
    public static function selected(string $id=''): ?array {
        if (!self::active()) return null;
        return self::connection($id !== '' ? $id : (string)(self::routing()['default'] ?? ''));
    }
}
