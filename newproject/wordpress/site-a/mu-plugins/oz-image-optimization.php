<?php
/**
 * Plugin Name: OZ Image Optimization
 * Description: Native WebP derivatives for uploads; original files remain available.
 * Version: 1.0.0
 */
defined('ABSPATH') || exit;

// Fills the gap between WordPress 300px and 600px images for phone product cards.
add_image_size('ozio-card',480,480,false);

function ozio_image_is_static($file) {
    if (!$file || !is_file($file)) return false;
    $mime = wp_get_image_mime($file);
    if ($mime === 'image/jpeg') return true;
    if (!in_array($mime, array('image/png', 'image/webp'), true)) return false;
    // Fail closed for formats that can contain animation.
    if (!class_exists('Imagick')) return ozio_static_chunks($file,$mime);
    try {
        $probe = new Imagick();
        $probe->pingImage($file);
        $static = $probe->getNumberImages() === 1;
        $probe->clear();
        return $static;
    } catch (Throwable $e) { return false; }
}
add_filter('image_editor_output_format', function ($formats, $file, $mime) {
    if (in_array($mime, array('image/jpeg','image/png'), true)
        && ($mime === 'image/jpeg' || !is_file($file) || ozio_image_is_static($file))
        && wp_image_editor_supports(array('mime_type'=>'image/webp'))) {
        $formats[$mime] = 'image/webp';
    }
    return $formats;
}, 10, 3);
add_filter('wp_editor_set_quality', function ($quality, $mime) {
    return $mime === 'image/webp' ? 82 : $quality;
}, 10, 2);
// WordPress scales large originals before generating intermediate sizes.
add_filter('big_image_size_threshold',function($threshold,$imagesize,$file) {
    return ozio_image_is_static($file) ? $threshold : false;
},10,3);
add_filter('intermediate_image_sizes_advanced', function ($sizes, $meta, $id) {
    $file = get_attached_file($id);
    if (in_array(get_post_mime_type($id), array('image/gif','image/png','image/webp'), true)
        && !ozio_image_is_static($file)) return array();
    return $sizes;
}, 10, 3);

function ozio_optimize_metadata($meta, $id) {
    $file = get_attached_file($id);
    if (empty($meta['width']) || empty($meta['height']) || !ozio_image_is_static($file)) return $meta;
    if (!empty($meta['sizes']['ozio-optimized']['file']) && is_file(dirname($file).'/'.$meta['sizes']['ozio-optimized']['file'])) return $meta;
    try {
        $editor = wp_get_image_editor($file);
        if (is_wp_error($editor)) throw new RuntimeException($editor->get_error_message());
        if (!$editor->supports_mime_type('image/webp')) return $meta;
        $size = $editor->get_size();
        if (max($size['width'], $size['height']) > 1600) {
            $resized = $editor->resize(1600,1600,false);
            if (is_wp_error($resized)) throw new RuntimeException($resized->get_error_message());
        }
        // A small uploaded WebP already is the desired display resource: do not re-encode it.
        if (wp_get_image_mime($file)==='image/webp' && max($size['width'],$size['height'])<=1600) {
            $saved = array('file'=>basename($file),'width'=>$size['width'],'height'=>$size['height'],'mime-type'=>'image/webp','filesize'=>filesize($file));
        } else {
            $editor->set_quality(82);
            $output = $editor->generate_filename('ozio-display',null,'webp');
            $saved = $editor->save($output,'image/webp');
            if (is_wp_error($saved)) throw new RuntimeException($saved->get_error_message());
            unset($saved['path']);
        }
        $meta['sizes']['ozio-optimized'] = $saved;
        delete_post_meta($id,'_ozio_image_optimization_error');
    } catch (Throwable $e) {
        update_post_meta($id,'_ozio_image_optimization_error',sanitize_text_field($e->getMessage()));
    }
    return $meta;
}
add_filter('wp_generate_attachment_metadata','ozio_optimize_metadata',20,2);

add_filter('image_downsize',function ($result,$id,$size) {
    if ($result || $size!=='full' || is_admin()) return $result;
    $meta=wp_get_attachment_metadata($id);
    $opt=$meta['sizes']['ozio-optimized'] ?? null;
    if (!$opt || !is_file(dirname(get_attached_file($id)).'/'.$opt['file'])) return $result;
    $url=wp_get_attachment_url($id);
    if (!$url) return $result;
    return array(substr($url,0,strrpos($url,'/')+1).$opt['file'],$opt['width'],$opt['height'],true);
},10,3);

// Avoid putting the heavier original JPEG/PNG back into a WebP srcset at the same width.
add_filter('wp_calculate_image_srcset',function ($sources,$size,$src,$meta,$id) {
    if (!str_contains($src,'.webp') || empty($meta['sizes'])) return $sources;
    $base=substr($src,0,strrpos($src,'/')+1);
    foreach($sources as $width=>$source) {
        if (str_contains($source['url'],'.webp')) continue;
        $replacement=null;
        foreach($meta['sizes'] as $candidate) {
            if (($candidate['mime-type'] ?? '')==='image/webp' && (int)$candidate['width']===(int)$width
                && wp_image_matches_ratio($size[0],$size[1],$candidate['width'],$candidate['height'])) {
                $replacement=$base.$candidate['file']; break;
            }
        }
        if ($replacement) $sources[$width]['url']=$replacement;
        else unset($sources[$width]);
    }
    return $sources;
},10,5);

// Detect animation without decoding large images on GD-only servers.
function ozio_static_chunks($file,$mime) {
    $stream=fopen($file,'rb');
    if (!$stream) return false;
    try {
        $length=filesize($file);
        if ($mime==='image/png') {
            if (fread($stream,8)!=="\x89PNG\r\n\x1a\n") return false;
            while (ftell($stream)+12<=$length) {
                $head=fread($stream,8); $size=unpack('N',substr($head,0,4))[1]; $type=substr($head,4,4);
                if ($type==='acTL') return false;
                if (ftell($stream)+$size+4>$length) return false;
                if ($type==='IEND') return $size===0;
                if (fseek($stream,$size+4,SEEK_CUR)!==0) return false;
            }
        } elseif ($mime==='image/webp') {
            $head=fread($stream,12);
            if (substr($head,0,4)!=='RIFF' || substr($head,8,4)!=='WEBP') return false;
            $end=unpack('V',substr($head,4,4))[1]+8;
            if ($end>$length) return false;
            while (ftell($stream)+8<=$end) {
                $head=fread($stream,8); $type=substr($head,0,4); $size=unpack('V',substr($head,4,4))[1];
                if ($type==='ANIM' || $type==='ANMF') return false;
                if (ftell($stream)+$size+($size%2)>$end) return false;
                if ($type==='VP8X') {
                    if ($size<1) return false;
                    if (ord(fread($stream,1)) & 2) return false;
                    $size--;
                    // VP8X is always ten bytes and thus even length.
                    if(fseek($stream,$size,SEEK_CUR)!==0) return false;
                } elseif(fseek($stream,$size+($size%2),SEEK_CUR)!==0) return false;
            }
            return ftell($stream)===$end;
        }
        return false;
    } finally { fclose($stream); }
}
