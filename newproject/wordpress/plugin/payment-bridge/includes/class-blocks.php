<?php
namespace OZPB;
defined('ABSPATH') || exit;
final class Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
    protected $name='ozpb';
    public function initialize(){ $this->settings=[]; }
    public function is_active(){ $gateway=new Gateway();return $gateway->is_available(); }
    public function get_payment_method_script_handles(){wp_register_script('ozpb-blocks',plugins_url('../assets/blocks.js',__FILE__),['wc-blocks-registry','wc-settings','wp-element','wp-html-entities'], '1.0.0',true);return ['ozpb-blocks'];}
    public function get_payment_method_data(){return ['title'=>'PayPal','description'=>__('Continue to securely pay with PayPal.', 'ozpb'),'supports'=>['products']];}
}
