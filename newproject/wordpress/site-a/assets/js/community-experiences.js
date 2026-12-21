(() => {
 const section=document.getElementById('community-experiences');
 if(!section)return;
 const track=section.querySelector('.oz-community-track');
 const prev=section.querySelector('.oz-community-prev');
 const next=section.querySelector('.oz-community-next');
 const update=()=>{prev.disabled=track.scrollLeft<=2;next.disabled=track.scrollLeft>=track.scrollWidth-track.clientWidth-2;};
 const move=direction=>{const card=track.querySelector('.oz-community-card');const step=card.getBoundingClientRect().width+parseFloat(getComputedStyle(track).gap);const count=Math.max(1,Math.floor((track.clientWidth+parseFloat(getComputedStyle(track).gap))/step));track.scrollBy({left:direction*step*count,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});};
 prev.addEventListener('click',()=>move(-1));next.addEventListener('click',()=>move(1));track.addEventListener('scroll',update,{passive:true});
 new ResizeObserver(update).observe(track);
 const mount=()=>{const product=document.querySelector('#root #product');if(!product)return false;product.after(section);section.hidden=false;update();return true;};
 if(!mount()){const root=document.getElementById('root');if(root){const observer=new MutationObserver(()=>{if(mount())observer.disconnect();});observer.observe(root,{childList:true,subtree:true});setTimeout(()=>{if(mount())observer.disconnect();},8000);}}
})();

// Both storefront carousels retain native touch scrolling and keyboard controls.
(() => {
    function enableMouseDrag(track) {
        let gesture = null;
        let suppressClick = false;

        let frame = 0;

        function stopGlide() {
            if (!frame) return;
            cancelAnimationFrame(frame);
            frame = 0;
            track.style.removeProperty('scroll-snap-type');
        }

        function glide(velocity) {
            const start = track.scrollLeft;
            const limit = track.scrollWidth - track.clientWidth;
            const reach = Math.min(track.clientWidth * 0.8, Math.abs(velocity) * 180);
            const projected = start + Math.sign(velocity) * reach;
            const left = track.getBoundingClientRect().left + track.clientLeft;
            const stops = [0, limit];
            for (const card of track.children) {
                stops.push(Math.min(limit, Math.max(0, start + card.getBoundingClientRect().left - left)));
            }
            const target = stops.reduce((best, stop) =>
                Math.abs(stop - projected) < Math.abs(best - projected) ? stop : best);
            const distance = target - start;
            if (Math.abs(distance) < 1 || matchMedia('(prefers-reduced-motion: reduce)').matches) {
                track.scrollLeft = target;
                return;
            }
            track.style.scrollSnapType = 'none';
            const duration = Math.min(520, 220 + Math.abs(distance) * 0.35);
            const began = performance.now();
            function animate(now) {
                const progress = Math.min(1, (now - began) / duration);
                track.scrollLeft = start + distance * (1 - (1 - progress) ** 3);
                if (progress < 1) frame = requestAnimationFrame(animate);
                else stopGlide();
            }
            frame = requestAnimationFrame(animate);
        }

        function finish(event) {
            if (!gesture || (event.pointerId != null && gesture.id !== event.pointerId)) return;
            suppressClick = gesture.dragging;
            if (gesture.dragging && event.type === 'pointerup') {
                glide(event.timeStamp - gesture.time < 100 ? gesture.velocity : 0);
            }
            gesture = null;
            track.classList.remove('is-mouse-dragging');
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', finish);
            window.removeEventListener('pointercancel', finish);
            window.removeEventListener('blur', finish);
        }

        function move(event) {
            if (!gesture || event.pointerId !== gesture.id) return;
            if (!(event.buttons & 1)) return finish(event);
            const delta = event.clientX - gesture.x;
            if (!gesture.dragging) {
                if (Math.abs(delta) < 5) return;
                gesture.dragging = true;
                track.classList.add('is-mouse-dragging');
                track.setPointerCapture(event.pointerId);
            }
            const elapsed = Math.max(1, event.timeStamp - gesture.time);
            const speed = (gesture.lastX - event.clientX) / elapsed;
            gesture.velocity = elapsed > 100 ? speed : 0.4 * gesture.velocity + 0.6 * speed;
            gesture.time = event.timeStamp;
            gesture.lastX = event.clientX;
            track.scrollLeft = gesture.scroll - delta;
        }

        const section = track.closest('section');
        section.addEventListener('pointerdown', stopGlide, true);
        section.addEventListener('keydown', stopGlide);
        track.addEventListener('wheel', stopGlide, { passive: true });
        track.addEventListener('pointerdown', event => {
            suppressClick = false;
            if (event.pointerType !== 'mouse' || event.button !== 0 || gesture) return;
            gesture = { id: event.pointerId, x: event.clientX, scroll: track.scrollLeft, dragging: false,
                lastX: event.clientX, time: event.timeStamp, velocity: 0 };
            window.addEventListener('pointermove', move);
            window.addEventListener('pointerup', finish);
            window.addEventListener('pointercancel', finish);
            window.addEventListener('blur', finish);
        });
        track.addEventListener('dragstart', event => event.preventDefault());
        track.addEventListener('click', event => {
            if (suppressClick && event.detail !== 0) {
                event.preventDefault();
                event.stopPropagation();
            }
            suppressClick = false;
        }, true);
    }

    function init() {
        document.querySelectorAll('.oz-community-track, .oz-label-track').forEach(enableMouseDrag);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
