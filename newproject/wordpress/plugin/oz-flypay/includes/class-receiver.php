<?php
namespace OzFly;

defined( 'ABSPATH' ) || exit;

final class Receiver {
	public const VIA = 'oz-flypay';

	/** B 站：A 站快照 → 校验映射 → 建镜像订单，返回收银台入口。 */
	public static function create( array $p ): array {
		\OZPB\Protocol::validate( $p );
		if ( $p['source'] !== \OZPB\Settings::get( 'source' ) || ! preg_match( '/^[a-f0-9]{64}$/D', $p['return_state'] ?? '' ) ) {
			throw new \InvalidArgumentException( __('The payment source or return link is invalid.', 'ozfly') );
		}
		return \OZPB\Storage::locked( 'ozfly-create-' . $p['source'] . '-' . $p['order_id'], static function () use ( $p ) {
			$fingerprint = hash( 'sha256', wp_json_encode( $p ) );
			$row         = Storage::find( $p['source'], (int) $p['order_id'] );
			if ( $row ) {
				if ( ! hash_equals( $row->fingerprint, $fingerprint ) ) {
					$saved = json_decode( $row->payload, true );
                    if ( is_array( $saved ) && $saved['billing']['email'] !== $p['billing']['email'] ) {
                        throw new \InvalidArgumentException( __('Payment has already started with a different billing email. If you have paid, do not pay again. Otherwise, restore the original email before retrying.', 'ozfly') );
                    }
                    throw new \InvalidArgumentException( __('This order has changed since payment started. Please check the original payment to avoid duplicate charges.', 'ozfly') );
				}
				if ( ! $row->wc_order || ! wc_get_order( $row->wc_order ) ) {
					throw new \RuntimeException( __('The payment order no longer exists. Please contact the store.', 'ozfly') );
				}
				if ( (int) $row->token_expires < time() ) {
					Storage::update( $row->id, array( 'token_expires' => time() + 86400 ) );
					$row = Storage::get( $row->id );
				}
				return self::response( $row );
			}
			$mapped = array();
			foreach ( $p['items'] as $line ) {
				$id      = \OZPB\Settings::get( 'mappings', array() )[ $line['product_id'] . ':' . $line['variation_id'] ] ?? 0;
				$product = wc_get_product( $id );
				if ( ! $product || ! $product->is_type( array( 'simple', 'variation' ) ) || $product->get_status() !== 'publish' ) {
					throw new \InvalidArgumentException( 'A 商品 ' . $line['product_id'] . ' / ' . $line['variation_id'] . ' 未绑定有效的 B 商品。' );
				}
				$mapped[] = $product;
			}
			global $wpdb;
			$wpdb->query( 'START TRANSACTION' );
			$order = null;
			try {
				$row = Storage::insert( array(
					'origin'        => $p['source'],
					'source_order'  => (int) $p['order_id'],
					'payload'       => wp_json_encode( $p ),
					'fingerprint'   => $fingerprint,
					'token'         => bin2hex( random_bytes( 32 ) ),
					'created'       => time(),
					'token_expires' => time() + 86400,
					'last_error'    => '',
				) );
				$order = wc_create_order( array( 'status' => 'pending', 'created_via' => self::VIA ) );
				if ( is_wp_error( $order ) ) {
					throw new \RuntimeException( $order->get_error_message() );
				}
				$order->update_meta_data( '_ozpb_receiver', 'yes' );
				$order->update_meta_data( '_ozfly_bridge_id', (int) $row->id );
				$order->update_meta_data( '_ozfly_source_order', (int) $p['order_id'] );
				$order->set_currency( $p['currency'] );
				$order->set_payment_method( 'camelpay_mastercard' );
				$order->set_payment_method_title( 'FlyPay — ' . $p['source'] );
				$order->set_prices_include_tax( false );
				$order->set_address( $p['billing'], 'billing' );
				$order->set_address( $p['shipping_address'], 'shipping' );
				$order->save();
				$productTax = 0;
				$shippingTax = 0;
				foreach ( $p['items'] as $i => $line ) {
					$item = new \WC_Order_Item_Product();
					$item->set_product( $mapped[ $i ] );
                    $item->set_name( $line['name'] );
					$item->set_quantity( $line['quantity'] );
					$item->set_subtotal( \OZPB\Protocol::decimal( $line['subtotal'] ) );
					$item->set_total( \OZPB\Protocol::decimal( $line['total'] ) );
					$item->set_taxes( array( 'total' => array( 0 => \OZPB\Protocol::decimal( $line['tax'] ) ), 'subtotal' => array( 0 => \OZPB\Protocol::decimal( $line['subtotal_tax'] ?? $line['tax'] ) ) ) );
					$item->add_meta_data( '_ozpb_actual_name', $line['name'] );
					$item->add_meta_data( '_ozpb_source_product', $line['product_id'] );
					$item->add_meta_data( '_ozpb_source_variation', $line['variation_id'] );
					$order->add_item( $item );
					$productTax += $line['tax'];
				}
				$shippingTotal = 0;
				foreach ( $p['shipping'] as $line ) {
					$item = new \WC_Order_Item_Shipping();
					$item->set_method_title( $line['name'] );
					$item->set_method_id( 'ozpb_source' );
					$item->set_total( \OZPB\Protocol::decimal( $line['total'] ) );
					$item->set_taxes( array( 'total' => array( 0 => \OZPB\Protocol::decimal( $line['tax'] ) ) ) );
					$order->add_item( $item );
					$shippingTotal += $line['total'];
					$shippingTax += $line['tax'];
				}
				foreach ( $p['fees'] as $line ) {
					$item = new \WC_Order_Item_Fee();
					$item->set_name( $line['name'] );
					$item->set_total( \OZPB\Protocol::decimal( $line['total'] ) );
					$item->set_taxes( array( 'total' => array( 0 => \OZPB\Protocol::decimal( $line['tax'] ) ) ) );
					$order->add_item( $item );
					$productTax += $line['tax'];
				}
				if ( $productTax + $shippingTax ) {
					$tax = new \WC_Order_Item_Tax();
					$tax->set_rate_id( 0 );
					$tax->set_label( 'Tax from source order' );
					$tax->set_tax_total( \OZPB\Protocol::decimal( $productTax ) );
					$tax->set_shipping_tax_total( \OZPB\Protocol::decimal( $shippingTax ) );
					$order->add_item( $tax );
				}
				$order->set_shipping_total( \OZPB\Protocol::decimal( $shippingTotal ) );
				$order->set_cart_tax( \OZPB\Protocol::decimal( $productTax ) );
				$order->set_shipping_tax( \OZPB\Protocol::decimal( $shippingTax ) );
				$discount    = array_sum( array_column( $p['items'], 'subtotal' ) ) - array_sum( array_column( $p['items'], 'total' ) );
				$discountTax = 0;
				foreach ( $p['items'] as $l ) {
					$discountTax += ( $l['subtotal_tax'] ?? $l['tax'] ) - $l['tax'];
				}
				$order->set_discount_total( \OZPB\Protocol::decimal( $discount ) );
				$order->set_discount_tax( \OZPB\Protocol::decimal( $discountTax ) );
				$order->set_total( \OZPB\Protocol::decimal( $p['total'] ) );
				$order->save();
				if ( \OZPB\Protocol::minor( $order->get_total() ) !== $p['total'] ) {
					throw new \RuntimeException( __('The payment order total does not match.', 'ozfly') );
				}
				Storage::update( $row->id, array( 'wc_order' => $order->get_id() ) );
				$wpdb->query( 'COMMIT' );
				return self::response( Storage::get( $row->id ) );
			} catch ( \Throwable $e ) {
				$wpdb->query( 'ROLLBACK' );
				if ( $order instanceof \WC_Order ) {
					clean_post_cache( $order->get_id() );
				}
				throw $e;
			}
		} );
	}

	public static function paymentUrl( int $id, string $token ): string {
		$args = array( 'ozpb_fly' => $id, 'token' => $token );
		if ( class_exists( '\\OZPB\\PaymentSignature' ) ) {
			$args = \OZPB\PaymentSignature::flyArgs( $id, $token );
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	private static function response( object $row ): array {
		return array(
			'bridge_id'   => (int) $row->id,
			'payment_url' => self::paymentUrl( (int) $row->id, (string) $row->token ),
		);
	}

	/** B 站：生成/复用 FlyPay 收银台地址（TEST 只允许 pay-test.flypay.com）。 */
	public static function hosted( int $id, string $token ): string {
		return \OZPB\Storage::locked( 'ozfly-hosted-' . $id, static function () use ( $id, $token ) {
			$row = Storage::get( $id );
			if ( ! $row || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! hash_equals( $row->token, $token ) ) {
				throw new \RuntimeException( __('The payment link is invalid.', 'ozfly') );
			}
			$order = wc_get_order( $row->wc_order );
			if ( ! $order ) {
				throw new \RuntimeException( __('The payment order no longer exists.', 'ozfly') );
			}
			if ( $order->is_paid() ) {
				return self::returnUrl( $row );
			}
			if ( (int) $row->token_expires < time() || ! $order->has_status( 'pending' ) ) {
				throw new \RuntimeException( __('This payment link has expired or the order cannot be paid.', 'ozfly') );
			}
			$gateway = self::flyGateway();
			$merchant = $order->get_meta( '_ozfly_merchant' );
			if ( $merchant && ! hash_equals( (string) $merchant, $gateway['merchant_id'] ) ) {
				throw new \RuntimeException( __('The payment recipient has changed. Please contact the store.', 'ozfly') );
			}
			$cached = $order->get_meta( '_ozfly_hosted_url' );
			if ( $cached ) {
				return $cached;
			}
			$invoice = $gateway['merchant_id'] . '_' . gmdate( 'YmdHis', (int) $row->created ) . '_' . $row->id;
			// An issued invoice must retain its original provider order_no even after upgrading.
            $fresh = ! $order->get_meta( '_ozfly_invoice' );
            $provider_no = (int) ( $order->get_meta( '_ozfly_provider_order_no' ) ?: ( $fresh ? $order->get_id() : $row->id ) );
            $order->update_meta_data( '_ozfly_provider_order_no', $provider_no );
            $order->update_meta_data( '_flypay_invoice', $invoice );
            $order->update_meta_data( '_ozfly_invoice', $invoice );
			$order->update_meta_data( '_ozfly_merchant', $gateway['merchant_id'] );
			$order->save();
			$payload = self::invoicePayload( $row, $order, $invoice, $gateway );
			$res     = json_decode( (string) ( new \InstPaymentsSDK() )->api_v1_payment( $payload, $gateway['api_secret'], $gateway['environment'] ), true );
			$url     = (string) ( $res['data']['payment_order_url'] ?? '' );
			// FlyPay/Inflyway: live cashier moved to pay.inflyway.com; keep legacy pay.flypay.com.
			$allowed = \OZPB\Settings::get( 'mode' ) === 'live'
				? array( 'pay.flypay.com', 'pay.inflyway.com' )
				: array( 'pay-test.flypay.com', 'pay-test.inflyway.com' );
			$url_host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
			if ( (string) ( $res['code'] ?? '' ) !== '2000' || empty( $res['success'] )
				|| wp_parse_url( $url, PHP_URL_SCHEME ) !== 'https' || ! in_array( $url_host, $allowed, true ) ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->error(
						sprintf(
							'FlyPay checkout URL rejected (bridge #%d): code=%s host=%s message=%s',
							$id,
							(string) ( $res['code'] ?? '' ),
							$url_host,
							(string) ( $res['message'] ?? '' )
						),
						array( 'source' => 'ozfly' )
					);
				}
				throw new \RuntimeException( __('FlyPay did not return a valid checkout address. Please try again later.', 'ozfly') );
			}
			if ( $gateway['environment'] === 'TEST' ) {
                as_schedule_single_action(time()+90,'ozfly_verify_receipt',[$order->get_id(),0],'oz-flypay',true);
            }
            $order->update_meta_data( '_ozfly_hosted_url', $url );
			$order->save();
			return $url;
		} );
	}

	private static function invoicePayload( object $row, \WC_Order $order, string $invoice, array $g ): array {
        $snapshot = json_decode( $row->payload, true );
        \OZPB\Protocol::validate( $snapshot );
        // FlyPay 收银台展示 B 站收款订单（镜像订单）的真实商品，不使用 A 站商品信息。
        $goods = [];
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            $qty = max( 1, (int) $item->get_quantity() );
            $sub = (float) $item->get_subtotal();
            $goods[] = array(
                'product_id'   => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
                'name'         => $product ? $product->get_name() : $item->get_name(),
                'quantity'     => $qty,
                'subtotal'     => $sub,
                'price'        => round( $sub / $qty, 2 ),
            );
        }
        if ( ! $goods ) {
            throw new \RuntimeException( __('The payment order contains no items.', 'ozfly') );
        }
		$billing  = $order->get_address( 'billing' );
		$shipping = array_merge( $billing, array_filter( $order->get_address( 'shipping' ), 'strlen' ) );
		$address  = static function ( array $a ): array {
			return array(
				'first_name'  => (string) ( $a['first_name'] ?? '' ),
				'last_name'   => (string) ( $a['last_name'] ?? '' ),
				'country'     => (string) ( $a['country'] ?? '' ),
				'city'        => (string) ( $a['city'] ?? '' ),
				'zipcode'     => (string) ( $a['postcode'] ?? '' ),
				'address_line'=> trim( (string) ( $a['address_1'] ?? '' ) . ' ' . (string) ( $a['address_2'] ?? '' ) ),
				'company'     => (string) ( $a['company'] ?? '' ),
				'state'       => (string) ( $a['state'] ?? '' ),
				'email'       => (string) ( $a['email'] ?? '' ),
				'phone'       => self::normalisePhone( (string) ( $a['phone'] ?? '' ), (string) ( $a['country'] ?? '' ) ),
			);
		};
		return array(
			'merchant_id'     => $g['merchant_id'],
			'remark'          => 'WMMS002',
			'invoice_id'      => $invoice,
			'order_no'        => (int) $order->get_meta( '_ozfly_provider_order_no' ),
			'currency'        => $order->get_currency(),
			'amount'          => $order->get_total(),
			'buyer_email'     => $order->get_billing_email(),
			'notify_url'      => self::notifyUrl(),
			'return_url'      => self::returnUrl( $row ),
			'additional_data' => array( 'tick_time' => '0' ),
			'billing'         => $address( $billing ),
			'shipping'        => $address( $shipping ),
			'goods'           => $goods,
			'payStyleIds'     => '["P00001"]',
			'source'          => 'S002',
			'payment_method'  => 'camelpay_mastercard',
		);
	}

	/**
	 * FlyPay 商户只接受已报备域名的异步通知地址。
	 * `ozfly_notify_origin` 可指定支付回调使用的主域（例如换域后仍保留的旧域），
	 * 留空则使用当前站点 home_url。
	 */
	/** FlyPay 要求收货/账单手机号必填；发送前统一为可识别的国际格式。 */
	private static function normalisePhone( string $phone, string $country ): string {
		$phone = preg_replace( '/[^\d+]/', '', trim( $phone ) );
		if ( $phone === '' ) {
			return '';
		}
		if ( str_starts_with( $phone, '00' ) ) {
			return '+' . ltrim( substr( $phone, 2 ), '+' );
		}
		if ( ! str_starts_with( $phone, '+' ) && 'AU' === strtoupper( $country ) ) {
			if ( str_starts_with( $phone, '0' ) ) {
				return '+61' . substr( $phone, 1 );
			}
			if ( str_starts_with( $phone, '61' ) && strlen( $phone ) >= 9 ) {
				return '+' . $phone;
			}
		}
		return $phone;
	}

	private static function notifyUrl(): string {
		$path  = '/wc-api/camelpay_visa_mastercard_webhook';
		$origin = trim( (string) get_option( 'ozfly_notify_origin', '' ) );
		$url    = $origin !== ''
			? untrailingslashit( $origin ) . $path
			: home_url( $path );
		return (string) apply_filters( 'ozfly_notify_url', $url );
	}

	private static function returnUrl( object $row ): string {
		$p    = json_decode( $row->payload, true );
		$host = \OZPB\ReturnHost::forCustomer( (string) ( $p['return_domain'] ?? '' ) );
		if ( $host === '' || ! \OZPB\ReturnHost::isValid( $host ) ) {
			$host = \OZPB\ReturnHost::normalize( (string) ( wp_parse_url( \OZPB\Settings::get( 'peer' ), PHP_URL_HOST ) ?? '' ) );
		}
		$args = array( 'ozpb_return' => (int) $row->source_order, 'ozpb_state' => $p['return_state'] );
		if ( class_exists( '\\OZPB\\PaymentSignature' ) ) {
			$args = \OZPB\PaymentSignature::returnArgs( (int) $row->source_order, (string) $p['return_state'] );
		}
		return add_query_arg( $args, 'https://' . $host );
	}

	/** B 站 FlyPay 商户（camelpay_mastercard）可用性检查。 */
	private static function flyGateway(): array {
		$s   = get_option( 'woocommerce_camelpay_mastercard_settings', array() );
		$env = strtoupper( (string) ( $s['environment'] ?? '' ) );
		// 原生飞来汇网关存 PROD；历史/文档里偶发 LIVE。SDK 只认 DEV/TEST/PROD。
		if ( $env === 'LIVE' ) {
			$env = 'PROD';
		}
		if ( ( $s['enabled'] ?? '' ) !== 'yes' || ! class_exists( '\InstPaymentsSDK' )
			|| empty( $s['merchant_id'] ) || empty( $s['api_secret'] ) || ( $s['api_webhook'] ?? '' ) !== 'yes'
			|| ! in_array( $env, array( 'TEST', 'PROD' ), true ) ) {
			throw new \RuntimeException( __('FlyPay is currently unavailable. Please contact the store.', 'ozfly') );
		}
		if ( \OZPB\Settings::get( 'mode' ) === 'live' && $env !== 'PROD' ) {
			throw new \RuntimeException( __('FlyPay payment configuration does not match live mode. Please contact the store.', 'ozfly') );
		}
		return array(
			'merchant_id' => (string) $s['merchant_id'],
			'api_secret'  => (string) $s['api_secret'],
			'environment' => $env,
		);
	}

    /** Read-only lookup at the authenticated TEST API; never creates a payment. */
    public static function reconcileTest(int $orderId): string {
        return \OZPB\Storage::locked('ozfly-receipt-'.$orderId, static function() use($orderId) {
            $row = Storage::byOrder($orderId);
            $order = wc_get_order($orderId);
            if (!$row || !$order || $order->get_created_via() !== self::VIA || $order->get_payment_method() !== 'camelpay_mastercard') {
                throw new \RuntimeException('Invalid FlyPay receiver order.');
            }
            if ($order->is_paid()) return 'already_paid';
            $g = self::flyGateway();
            $hosted_host = strtolower( (string) ( wp_parse_url( (string) $order->get_meta( '_ozfly_hosted_url' ), PHP_URL_HOST ) ?: '' ) );
            if ($g['environment'] !== 'TEST' || $order->get_meta('_ozfly_merchant') !== $g['merchant_id']
                || ! in_array( $hosted_host, array( 'pay-test.flypay.com', 'pay-test.inflyway.com' ), true ) ) {
                throw new \RuntimeException('TEST merchant or checkout mismatch.');
            }
            $number = (string)($order->get_meta('_ozfly_provider_order_no') ?: $row->id);
            $res = wp_remote_post('https://payapi-test.inflyway.com/paycenter/api/order/payment/query', [
                'timeout'=>12,'redirection'=>0,'headers'=>['Content-Type'=>'application/json',
                'Authorization'=>'Basic '.base64_encode($g['merchant_id'].':'.$g['api_secret'])],
                'body'=>wp_json_encode(['merchant_id'=>$g['merchant_id'],'order_no'=>$number])]);
            if (is_wp_error($res) || wp_remote_retrieve_response_code($res)!==200) throw new \RuntimeException('TEST payment query unavailable.');
            $reply = json_decode(wp_remote_retrieve_body($res),true);
            $p = $reply['data'] ?? [];
            if (empty($reply['success']) || (string)($reply['code']??'')!=='2000' || !isset($p['amount']) || !is_numeric($p['amount'])) {
                throw new \RuntimeException('Invalid TEST payment query response.');
            }
            $canonical = '';
            foreach (['amount','currency','invoice_id','merchant_id','order_no','payment_order_id','status'] as $field) {
                if (!isset($p[$field]) || !is_scalar($p[$field])) throw new \RuntimeException('Incomplete signed receipt.');
                $canonical .= $field === 'amount' ? number_format((float)$p[$field],4,'.','') : $p[$field];
            }
            if (!hash_equals(strtoupper(hash('sha256',$g['api_secret'].$canonical)),strtoupper($p['hash']??''))
                || (string)$p['order_no']!==$number || $p['invoice_id']!==$order->get_meta('_ozfly_invoice')
                || $p['merchant_id']!==$g['merchant_id'] || $p['currency']!==$order->get_currency()
                || (float)$p['amount']!==(float)$order->get_total() || !preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/D',$p['payment_order_id'])) {
                throw new \RuntimeException('TEST payment evidence mismatch.');
            }
            if ((string)$p['status']==='01') {
                if (!$order->has_status('pending') || !$order->payment_complete($p['payment_order_id'])) {
                    throw new \RuntimeException('Cannot complete receiver order; review required.');
                }
            }
            return (string)$p['status'];
        });
    }

    public static function verifyReceipt(int $id, int $attempt): void {
        try { $state=self::reconcileTest($id); }
        catch (\Throwable $e) { $state='retry'; wc_get_logger()->warning($e->getMessage(),['source'=>'ozfly']); }
        if (in_array($state,['retry','00','06'],true) && $attempt<26) {
            as_schedule_single_action(time()+min(3600,90*(2**min(6,$attempt))), 'ozfly_verify_receipt', [$id,$attempt+1], 'oz-flypay',true);
        }
    }

	public static function routes(): void {
        \OZPB\Transport::route('/flypay/status','POST', static function($request) {
            $q = $request->get_json_params();
            $row = Storage::get((int)($q['bridge_id'] ?? 0));
            if (!$row || (int)$row->source_order !== ($q['order_id'] ?? 0) || $row->origin !== \OZPB\Settings::get('source')) {
                throw new \InvalidArgumentException('支付关联不一致。');
            }
            $o = wc_get_order($row->wc_order);
            if (!$o || !$o->is_paid() || !$o->get_transaction_id()) return ['paid'=>false];
            return ['paid'=>true,'event'=>['source'=>$row->origin,'order_id'=>(int)$row->source_order,
                'bridge_id'=>(int)$row->id,'currency'=>$o->get_currency(),'total'=>\OZPB\Protocol::minor($o->get_total()),
                'refunded'=>\OZPB\Protocol::minor(wc_format_decimal($o->get_total_refunded(),2)), 'status'=>'paid','tx'=>$o->get_transaction_id()]];
        });
		\OZPB\Transport::route( '/flypay/payments', 'POST', static function ( $request ) {
			return self::create( (array) $request->get_json_params() );
		} );
	}

	public static function hooks(): void {
		add_action( 'template_redirect', array( self::class, 'page' ), 0 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'paymentComplete' ), 10, 1 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'orderRefunded' ), 10, 2 );
		add_action( 'ozfly_verify_receipt', [self::class,'verifyReceipt'], 10, 2 );
		add_action( 'ozfly_sync_paid', array( self::class, 'syncPaid' ), 10, 2 );
		foreach ( array( 'woocommerce_can_reduce_order_stock', 'woocommerce_can_restore_order_stock', 'woocommerce_order_needs_payment' ) as $hook ) {
			add_filter( $hook, static function ( $v, $o ) {
				return $o instanceof \WC_Order && $o->get_created_via() === self::VIA ? false : $v;
			}, 999, 2 );
		}
		foreach ( array( 'new_order', 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_note', 'customer_invoice' ) as $email ) {
			add_filter( 'woocommerce_email_enabled_' . $email, static function ( $v, $o ) {
				return $o instanceof \WC_Order && $o->get_created_via() === self::VIA ? false : $v;
			}, 999, 2 );
		}
	}

	/** B 站：?ozpb_fly=<id>&token=… → FlyPay 收银台。 */
	public static function page(): void {
		if ( \OZPB\Settings::role() !== 'receiver' ) {
			return;
		}
		$id = absint( $_GET['ozpb_fly'] ?? 0 );
		if ( ! $id ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			self::renderError(
				__( 'The payment link is invalid.', 'ozfly' ),
				__( 'Payment link invalid', 'ozfly' ),
				'',
				404
			);
		}
		try {
			$url = self::hosted( $id, $token );
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
			header( 'X-Robots-Tag: noindex, nofollow' );
			wp_redirect( $url, 303 );
			exit;
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					sprintf( 'FlyPay 收银台打开失败（bridge #%d）：%s', $id, $e->getMessage() ),
					array( 'source' => 'ozfly' )
				);
			}
			$order_url = '';
			try {
				$row = Storage::get( $id );
				if ( $row && hash_equals( (string) $row->token, $token ) ) {
					$order_url = self::returnUrl( $row );
				}
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			}
			self::renderError(
				__( 'We could not confirm this payment. Please check your order or contact the store before paying again.', 'ozfly' ),
				__( 'Payment unavailable', 'ozfly' ),
				$order_url,
				409
			);
		}
	}

	/** 渲染 FlyPay 入口失败页（替代默认 wp_die）。 */
	private static function renderError( string $message, string $title, string $order_url = '', int $status = 409 ): void {
		// $message / $title / $order_url / $status 供 templates/payment-error.php 使用。
		require dirname( __DIR__ ) . '/templates/payment-error.php';
		exit;
	}

	/** B 站：镜像订单被 FlyPay 回执标记已付后，向 A 站同步。 */
	public static function paymentComplete( int $orderId ): void {
		if ( \OZPB\Settings::role() !== 'receiver' ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || $order->get_created_via() !== self::VIA || ! $order->get_transaction_id() ) {
			return;
		}
		$row = Storage::byOrder( (int) $order->get_id() );
		if ( ! $row || $row->sync_state === 'synced' ) {
			return;
		}
		Storage::update( $row->id, array(
			'tx_id'       => $order->get_transaction_id(),
			'status'      => 'paid',
			'sync_state'  => 'pending',
			'next_attempt'=> 0,
		) );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'ozfly_sync_paid', array( (int) $order->get_id() ), 'oz-flypay', true );
		} else {
			self::syncPaid( (int) $order->get_id(), 0 );
		}
	}

	/** B 站：退款后重新推送最新退款额给 A 站。 */
	public static function orderRefunded( int $orderId, int $refundId ): void {
		if ( \OZPB\Settings::role() !== 'receiver' ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || $order->get_created_via() !== self::VIA ) {
			return;
		}
		$row = Storage::byOrder( $orderId );
		if ( ! $row || $row->status !== 'paid' || $row->sync_state !== 'synced' ) {
			return;
		}
		Storage::update( $row->id, array( 'sync_state' => 'pending', 'next_attempt' => 0 ) );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'ozfly_sync_paid', array( $orderId ), 'oz-flypay', true );
		}
	}

	public static function syncPaid( int $orderId, int $attempt = 0 ): void {
		if ( \OZPB\Settings::role() !== 'receiver' ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || $order->get_created_via() !== self::VIA || ! $order->get_transaction_id() ) {
			return;
		}
		$row = Storage::byOrder( $orderId );
		if ( ! $row || $row->sync_state === 'synced' ) {
			return;
		}
		try {
			$total = (float) $order->get_total();
			$event = array(
				'source'   => \OZPB\Settings::get( 'source' ),
				'order_id' => (int) $row->source_order,
				'bridge_id'=> (int) $row->id,
				'currency' => $order->get_currency(),
				'total'    => \OZPB\Protocol::minor( $order->get_total() ),
				'refunded' => \OZPB\Protocol::minor( wc_format_decimal( $order->get_total_refunded(), 2 ) ),
				'status'   => ( (float) $order->get_total_refunded() >= $total && $total > 0 ) ? 'refunded' : 'paid',
				'tx'       => $order->get_transaction_id(),
			);
			$result = \OZPB\Transport::request( 'POST', '/flypay/paid', $event );
			if ( empty( $result['ok'] ) ) {
				throw new \RuntimeException( '来源站未确认付款回执。' );
			}
			Storage::update( $row->id, array( 'sync_state' => 'synced', 'last_error' => '', 'attempts' => 0 ) );
		} catch ( \Throwable $e ) {
			$attempts = (int) $row->attempts + 1;
			Storage::update( $row->id, array(
				'attempts'    => $attempts,
				'next_attempt'=> time() + min( 21600, 60 * ( 2 ** min( $attempts, 8 ) ) ),
				'last_error'  => sanitize_text_field( $e->getMessage() ),
			) );
			if ( $attempts < 8 ) {
                as_schedule_single_action( time() + min(21600, 60 * (2 ** $attempts)), 'ozfly_sync_paid', [$orderId,$attempts], 'oz-flypay', true );
            }
            if ( $attempts === 8 ) {
				wc_get_logger()->error( 'FlyPay 支付 ' . $row->id . ' 通知 A 持续失败，请检查 WooCommerce → 跨站支付。', array( 'source' => 'ozfly' ) );
			}
		}
	}
}
