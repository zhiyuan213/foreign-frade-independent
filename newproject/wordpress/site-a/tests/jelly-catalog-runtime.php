<?php
if (wp_get_environment_type() !== 'local') throw new RuntimeException('Local testing only');
function jelly_assert($ok,$msg){if(!$ok)throw new RuntimeException($msg);echo 'PASS '.$msg.PHP_EOL;}
$old=get_option('oz_bogo_offer',[]);
try {
 foreach ([false,true] as $offer) {
  $b=(array)$old;$b['enabled']=$offer;if($offer && (int)($b['end']??0)<time())$b['end']=time()+3600;update_option('oz_bogo_offer',$b);
  oz_jelly_ensure_products();$config=oz_store_config();$catalog=$config['catalog'];
  foreach(['super','lovegra'] as $kind){jelly_assert(count($catalog[$kind])===count($catalog['kamagra']),$kind.' pack count '.($offer?'offer':'regular'));
   foreach($catalog['kamagra'] as $i=>$base){$copy=$catalog[$kind][$i];$p=wc_get_product($copy['productId']);jelly_assert($p && $p->get_id()!==$base['productId'] && $copy['available'] && (float)$copy['price']===(float)wc_get_price_to_display($p) && strpos(strtolower($p->get_name()),$kind==='super'?'super kamagra':'lovegra')!==false,$kind.' '.$base['id'].' identity and own price');}
  }
 }
 $b=(array)$old;$b['enabled']=false;update_option('oz_bogo_offer',$b);
 $base=wc_get_product((int)get_option('oz_pack_products')[1]);$id=wc_get_product_id_by_sku('oz-jelly-super-'.$base->get_id());$clone=wc_get_product($id);$oldBase=$base->get_regular_price('edit');$oldClone=$clone->get_regular_price('edit');$oldSale=$clone->get_sale_price('edit');
 try{
  $clone->set_regular_price('19.50');$clone->set_sale_price('');$clone->save();
  $base->set_regular_price('37.25');$base->save();
  wc_delete_product_transients($base->get_id());wc_delete_product_transients($id);
  $clone=wc_get_product($id);
  jelly_assert(abs((float)$clone->get_price()-19.5)<0.001,'clone keeps its own price');
  jelly_assert(abs((float)wc_get_product($base->get_id())->get_price()-37.25)<0.001,'base price stays independent');
  $shown=null;foreach(oz_store_config()['catalog']['super'] as $pack){if((int)$pack['productId']===$id)$shown=(float)$pack['price'];}
  jelly_assert(abs($shown-(float)wc_get_price_to_display($clone))<0.001,'catalog shows the clone price');
  jelly_assert(abs($shown-(float)wc_get_price_to_display(wc_get_product($base->get_id())))>0.01,'catalog does not copy the base price');
 }finally{
  $base=wc_get_product($base->get_id());$base->set_regular_price($oldBase);$base->save();
  $clone=wc_get_product($id);$clone->set_regular_price($oldClone);$clone->set_sale_price($oldSale);$clone->save();
 }
}finally{update_option('oz_bogo_offer',$old);}
