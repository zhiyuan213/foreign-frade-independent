<?php
// Reproducible build step; originals remain in public/assets for full-size links.
$dir=dirname(__DIR__).'/public/assets'; $manifest=array();
foreach(glob($dir.'/*') as $file) {
 if (!in_array(strtolower(pathinfo($file,PATHINFO_EXTENSION)),array('jpg','jpeg','png','gif'),true)) continue;
 $image=new Imagick($file);
 if ($image->getNumberImages()!==1) { $image->clear(); continue; }
 if (method_exists($image,'autoOrient')) $image->autoOrient(); $w=$image->getImageWidth(); $h=$image->getImageHeight();
 $widths=array_unique(array_merge(array_filter(array(160,320,480,640,800,1024,1280,1600),fn($v)=>$v<$w),array(min($w,1600))));
 $variants=array();
 foreach($widths as $width) {
  $copy=clone $image; $height=(int)round($h*$width/$w);
  $copy->resizeImage($width,$height,Imagick::FILTER_LANCZOS,1);
  $copy->stripImage(); $copy->setImageFormat('webp'); $copy->setImageCompressionQuality(82);
  $name=pathinfo($file,PATHINFO_FILENAME).'-'.$width.'.webp';
  $copy->writeImage($dir.'/'.$name); $copy->clear();
  $variants[]=array('file'=>$name,'width'=>$width,'height'=>$height,'bytes'=>filesize($dir.'/'.$name));
 }
 $manifest[basename($file)]=array('width'=>$w,'height'=>$h,'variants'=>$variants);
 $image->clear();
}
file_put_contents($dir.'/images.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo 'Optimized '.count($manifest)." static images\n";
