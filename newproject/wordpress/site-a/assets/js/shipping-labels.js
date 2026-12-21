(() => {
 const section=document.getElementById('shipping-labels');
 const dialog=document.querySelector('.oz-label-dialog');
 if(!section || !dialog) return;
 const track=section.querySelector('.oz-label-track');
 const previous=section.querySelector('.oz-label-prev');
 const next=section.querySelector('.oz-label-next');
 const updateControls=()=>{previous.disabled=track.scrollLeft<=2;next.disabled=track.scrollLeft>=track.scrollWidth-track.clientWidth-2;};
 const browse=direction=>{const card=track.querySelector('.oz-label-card');const step=card.getBoundingClientRect().width+parseFloat(getComputedStyle(track).gap);const count=Math.max(1,Math.floor((track.clientWidth+parseFloat(getComputedStyle(track).gap))/step));track.scrollBy({left:direction*step*count,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});};
 previous.addEventListener('click',()=>browse(-1));
 next.addEventListener('click',()=>browse(1));
 track.addEventListener('scroll',updateControls,{passive:true});
 new ResizeObserver(updateControls).observe(track);
 let opener=null;
 const mount=()=>{const shipping=document.querySelector('#root #shipping');if(shipping){shipping.after(section);section.hidden=false;return true;}return false;};
 if(!mount()){const observer=new MutationObserver(()=>{if(mount())observer.disconnect();});const root=document.getElementById('root');if(root)observer.observe(root,{childList:true,subtree:true});}
 section.addEventListener('click',event=>{const card=event.target.closest('.oz-label-card');if(!card)return;opener=card;const source=card.querySelector('img');const target=dialog.querySelector('img');target.src=source.dataset.fullSrc||source.src;target.alt=source.alt;dialog.showModal();});
 dialog.querySelector('button').addEventListener('click',()=>dialog.close());
 dialog.addEventListener('click',e=>{if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)dialog.close();}});
 dialog.addEventListener('close',()=>opener?.focus({preventScroll:true}));
})();
