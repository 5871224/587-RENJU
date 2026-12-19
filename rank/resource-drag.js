'use strict';
window.bindResourceDrag = function(table,move) {
    const body = table.tBodies[0];
    const key = row=>row.dataset.resourceCategory;
    const visible = ()=>Array.from(body.rows).filter(row=>!row.hidden);
    let drag,frame;
    function reset() {
        cancelAnimationFrame(frame);
        if (!drag) return;
        drag.mark?.classList.remove('resource-drop-before','resource-drop-after');
        drag.rows.forEach(row=>row.classList.remove('resource-dragging'));
        drag = null;
    }
    function locate() {
        if (!drag) return;
        const {source,whole,y} = drag;
        const top = table.tHead.getBoundingClientRect().height + (document.querySelector('.topbar')?.offsetHeight || 0);
        if (y < top+35) window.scrollBy(0,-12);
        else if (y > innerHeight-50) window.scrollBy(0,12);
        const rows = visible();
        const hit = Math.min(innerHeight-1,Math.max(top+1,y));
        const target = rows.find(row=>{
            const rect = row.getBoundingClientRect();
            return hit>=rect.top && hit<rect.bottom;
        });
        drag.mark?.classList.remove('resource-drop-before','resource-drop-after');
        drag.target = null;
        if (target && target!==source && (whole ? key(target)!==key(source) : key(target)===key(source))) {
            const region = whole ? rows.filter(row=>key(row)===key(target)) : [target];
            const first = region[0], last = region[region.length-1];
            const after = hit > (first.getBoundingClientRect().top+last.getBoundingClientRect().bottom)/2;
            drag.target = target;
            drag.after = after;
            drag.mark = after ? last : first;
            drag.mark.classList.add(after ? 'resource-drop-after' : 'resource-drop-before');
        }
        frame = requestAnimationFrame(locate);
    }
    body.addEventListener('pointerdown',event=>{
        const grip = event.target.closest('.resource-drag-handle');
        if (!grip || event.button!==0 || table.dataset.editing || drag) return;
        const source = grip.closest('tr');
        const whole = !!grip.dataset.groupHandle;
        const rows = whole ? visible().filter(row=>key(row)===key(source)) : [source];
        grip.setPointerCapture(event.pointerId);
        drag = {source,whole,rows,y:event.clientY,id:event.pointerId};
        rows.forEach(row=>row.classList.add('resource-dragging'));
        frame = requestAnimationFrame(locate);
    });
    body.addEventListener('pointermove',event=>{
        if (drag && drag.id===event.pointerId) drag.y = event.clientY;
    });
    body.addEventListener('pointerup',event=>{
        if (!drag || drag.id!==event.pointerId) return;
        cancelAnimationFrame(frame);
        drag.y = event.clientY;
        locate();
        const {source,target,whole,after} = drag;
        reset();
        if (target) move(source,target,whole,after);
    });
    body.addEventListener('lostpointercapture',reset);
    body.addEventListener('pointercancel',reset);
    window.addEventListener('blur',reset);
    document.addEventListener('keydown',event=>{if(event.key==='Escape') reset();});
    body.addEventListener('keydown',event=>{
        const grip = event.target.closest('.resource-drag-handle');
        if (!grip || table.dataset.editing || !['ArrowUp','ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        const whole = !!grip.dataset.groupHandle;
        const row = grip.closest('tr');
        const list = visible().filter(r=>whole ? !r.cells[0].hidden : key(r)===key(row));
        const after = event.key==='ArrowDown';
        const target = list[list.indexOf(row)+(after?1:-1)];
        if (target) move(row,target,whole,after);
    });
};
