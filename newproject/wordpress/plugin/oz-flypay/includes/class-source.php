<?php
namespace OzFly;

defined( 'ABSPATH' ) || exit;

final class Source {
	public const GATEWAY = 'oz_flypay';

    private static function recoverPaidOrder($order): bool {
        if (!$order || $order->get_payment_method() !== self::GATEWAY || !$order->get_meta('_ozfly_bridge_id')) return false;
        if ($order->is_paid()) return true;
        return \OZPB\Transport::using(\OZPB\Sites::forOrder($order),static function()use($order){
        $status = \OZPB\Transport::request('POST','/flypay/status', [
            'order_id'=>(int)$order->get_id(),'bridge_id'=>(int)$order->get_meta('_ozfly_bridge_id')]);
        if (empty($status['paid'])) return false;
        self::paid($status['event']);
        return wc_get_order($order->get_id())->is_paid();
        });
    }

    public static function checkReturn(): void {
        $id=absint($_GET['ozpb_return'] ?? 0);
        if (!$id) return;
        $order=wc_get_order($id);
        $state=$order ? $order->get_meta('_ozpb_return_state') : '';
        if (!$order || $order->get_payment_method() !== self::GATEWAY || !$state || !hash_equals($state,(string)($_GET['ozpb_state'] ?? ''))) return;
        try {
            if (self::recoverPaidOrder($order)) { wp_safe_redirect($order->get_checkout_order_received_url()); exit; }
        } catch (\Throwable $e) { /* The durable receiver job continues independently. */ }
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        $returnArgs = ['ozpb_return'=>$id,'ozpb_state'=>$state];
        if (class_exists('\\OZPB\\PaymentSignature')) {
            $returnArgs = \OZPB\PaymentSignature::returnArgs((int)$id,(string)$state);
        }
        $retry = add_query_arg($returnArgs,home_url('/'));
        require dirname(__DIR__, 2).'/payment-bridge/templates/payment-pending.php';
        exit;
    }

	/** A 站：下单后发起跨站 FlyPay 付款，返回 B 站收银台跳转地址。 */
	public static function pay( int $orderId ): array {
        $current = wc_get_order($orderId);
        if (self::recoverPaidOrder($current)) {
            return ['result'=>'success','redirect'=>$current->get_checkout_order_received_url()];
        }
		return \OZPB\Storage::locked( 'source-' . $orderId, static function () use ( $orderId ) {
			$order = wc_get_order( $orderId );
			if ( ! $order || ! $order->needs_payment() || $order->get_payment_method() !== self::GATEWAY ) {
				throw new \RuntimeException( __('This order cannot be paid with the selected payment method.', 'ozfly') );
			}
			$connection = \OZPB\Sites::bind($order);
            return \OZPB\Transport::using($connection,static function()use($order,$orderId){
			if ( ! $order->get_meta( '_ozpb_return_state' ) ) {
				$order->update_meta_data( '_ozpb_return_state', bin2hex( random_bytes( 32 ) ) );
				$order->save();
			}
            $payload=$order->get_meta('_ozfly_payment_snapshot');
            if(!is_array($payload) || !$payload){
                $payload=\OZPB\Source::snapshot($order);$payload['key']=$order->get_order_key();
                $order->update_meta_data('_ozfly_payment_snapshot',$payload);$order->save();
            }
            if(\OZPB\Protocol::minor($order->get_total())!==$payload['total'] || $order->get_currency()!==$payload['currency'])throw new \RuntimeException(__('The order total has changed. Please contact the store before paying again.', 'ozfly'));

			$result = \OZPB\Transport::request( 'POST', '/flypay/payments', $payload );
			$peer   = wp_parse_url( \OZPB\Settings::get( 'peer' ) );
			$url    = wp_parse_url( (string) ( $result['payment_url'] ?? '' ) );
			if ( empty( $result['bridge_id'] ) || (string) ( $url['host'] ?? '' ) !== (string) ( $peer['host'] ?? '' ) || (string) ( $url['scheme'] ?? '' ) !== (string) ( $peer['scheme'] ?? '' ) ) {
				throw new \RuntimeException( __('The payment address is unavailable. Please try again later.', 'ozfly') );
			}
			$old = (int) $order->get_meta( '_ozfly_bridge_id' );
			if ( $old && $old !== (int) $result['bridge_id'] ) {
				throw new \RuntimeException( __('The payment reference has changed. Please contact the store.', 'ozfly') );
			}
			$order->update_meta_data( '_ozfly_bridge_id', (int) $result['bridge_id'] );
			$order->update_meta_data( '_ozfly_total', $payload['total'] );
			$order->save();
			return array( 'result' => 'success', 'redirect' => $result['payment_url'] );
            });
		} );
	}

	/** A 站：B 站付款成功/退款后回执。 */
	public static function paid( array $event ): array {
		$id = (int) ( $event['order_id'] ?? 0 );
		if ( ! $id || ( $event['source'] ?? '' ) !== \OZPB\Settings::get( 'source' )
			|| ! is_int( $event['total'] ?? null ) || $event['total'] < 1
			|| ! is_int( $event['refunded'] ?? null ) || $event['refunded'] < 0 || $event['refunded'] > $event['total']
			|| ! is_string( $event['tx'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $event['tx'] )
			|| ! is_string( $event['currency'] ?? null ) || ! in_array( $event['currency'], \OZPB\Protocol::CURRENCIES, true ) ) {
			throw new \InvalidArgumentException( __('The payment confirmation is invalid.', 'ozfly') );
		}
		return \OZPB\Storage::locked( 'source-' . $id, static function () use ( $id, $event ) {
			$order = wc_get_order( $id );
			if ( ! $order || $order->get_payment_method() !== self::GATEWAY
				|| (int) $order->get_meta( '_ozfly_bridge_id' ) !== (int) ( $event['bridge_id'] ?? 0 )
				|| $order->get_currency() !== $event['currency']
				|| \OZPB\Protocol::minor( $order->get_total() ) !== $event['total'] ) {
				throw new \InvalidArgumentException( __('The order reference or payment amount does not match. Please contact the store.', 'ozfly') );
			}
            \OZPB\Sites::assertOrder($order);
			$already = \OZPB\Protocol::minor( wc_format_decimal( $order->get_total_refunded(), 2 ) );
			if ( $event['refunded'] > $already ) {
				$refund = wc_create_refund( array(
					'order_id'       => $order->get_id(),
					'amount'         => \OZPB\Protocol::decimal( $event['refunded'] - $already ),
					'reason'         => 'B 站 FlyPay 退款同步',
					'refund_payment' => false,
					'restock_items'  => false,
				) );
				if ( is_wp_error( $refund ) ) {
					throw new \RuntimeException( __('Refund synchronisation failed: ', 'ozfly') . $refund->get_error_message() );
				}
			}
			if ( $event['status'] === 'refunded' && (int) $event['refunded'] >= $event['total'] ) {
				if ( ! $order->has_status( 'refunded' ) && ! $order->is_paid() ) {
					$order->update_status( 'refunded', 'B 站 FlyPay 已全额退款。' );
				}
			} elseif ( ! $order->is_paid() && ! $order->has_status( array( 'cancelled', 'refunded', 'on-hold' ) ) ) {
				$stored = $order->get_meta( '_ozfly_tx' );
				if ( $stored && ! hash_equals( (string) $stored, $event['tx'] ) ) {
					throw new \InvalidArgumentException( __('The transaction reference has changed. Please contact the store.', 'ozfly') );
				}
				if ( ! $order->payment_complete( $event['tx'] ) ) {
					throw new \RuntimeException( __('The payment status could not be updated.', 'ozfly') );
				}
				$order->update_meta_data( '_ozfly_tx', $event['tx'] );
				$order->save();
			}
            \OZPB\Sites::recordPayment($order);
			return array( 'ok' => true );
		} );
	}

	public static function routes(): void {
		\OZPB\Transport::route( '/flypay/paid', 'POST', static function ( $request ) {
			return self::paid( (array) $request->get_json_params() );
		} );
	}
}
