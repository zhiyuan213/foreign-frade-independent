export function staticImage(manifest, base, file, sizes) {
 const entry=manifest?.[file];
 if (!entry?.variants?.length) return {src:base+file};
 const variants=entry.variants;
 const chosen=variants.find(v=>v.width>=800)||variants.at(-1);
 return {src:base+chosen.file,srcSet:variants.map(v=>`${base}${v.file} ${v.width}w`).join(', '),sizes,width:entry.width,height:entry.height};
}
