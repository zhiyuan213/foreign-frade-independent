<?php
if (wp_get_environment_type() !== 'local') throw new RuntimeException('Local testing only');
$config=oz_store_config();$orders=[];
try{foreach(['kamagra','super','lovegra'] as $kind){foreach($config['catalog'][$kind] as $pack){$p=wc_get_product($pack['productId']);$order=wc_create_order();$orders[]=$order;$order->set_currency('AUD');$order->add_product($p,1);$order->calculate_totals(false);$item=reset($order->get_items());if($item->get_product_id()!==$p->get_id() || (float)$item->get_total()!==(float)$pack['price'])throw new RuntimeException('Order item mismatch: '.$kind);echo 'PASS '.$kind.' pack '.$pack['id'].' order identity and amount'.PHP_EOL;}}}finally{foreach($orders as $order)$order->delete(true);}
