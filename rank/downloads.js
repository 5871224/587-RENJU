'use strict';
const state = JSON.parse(document.getElementById('initial').textContent);
const form = document.getElementById('download-form');
const fields = document.getElementById('fields');
const feedback = document.getElementById('status');
const topbar = document.querySelector('.topbar');
if (topbar) new ResizeObserver(()=>{
    form.style.setProperty('--download-top',topbar.offsetHeight+'px');
}).observe(topbar);
const expanded = new WeakSet();
const panels = new WeakMap();
let dirty = false;
function message(text, error = false) {
    feedback.textContent = text;
    feedback.classList.toggle('error',error);
}
function change() {
    dirty = true;
    message('尚未儲存');
}
function make(parent, tag, text = '', cls = '') {
    const el = document.createElement(tag);
    el.className = cls;
    el.textContent = text;
    parent.append(el);
    return el;
}
function button(parent, title, click, disabled = false) {
    const el = make(parent,'button',title,'btn');
    el.type = 'button';
    el.disabled = disabled;
    el.onclick = click;
    return el;
}
function field(parent, obj, key, label, type = 'text', update = () => {}) {
    const check = type === 'checkbox';
    const inline = !!parent.closest('td') && !parent.closest('.link-details');
    const box = inline ? parent : make(parent,'label',label,check ? 'check' : '');
    const input = make(box,type === 'textarea' ? 'textarea' : 'input');
    if (inline) input.setAttribute('aria-label',label);
    if (type === 'textarea') input.rows = inline ? 1 : 2;
    if (type !== 'textarea') input.type = type;
    if (check) input.checked = obj[key];
    else input.value = obj[key] || '';
    input.required = ['title','name','url'].includes(key);
    input.oninput = () => {
        obj[key] = check ? input.checked : input.value;
        change();
        update();
    };
    return input;
}
function downloadLink(parent, obj, key, title, caption = null) {
    const box = make(parent,'div','','download-link');
    const input = field(box,obj,key,title);
    const picker = make(box,'input');
    picker.type = 'file';
    picker.hidden = true;
    picker.accept = form.dataset.accept;
    const choose = iconButton(box,'upload','上傳檔案',()=>picker.click());
    choose.setAttribute('aria-label','上傳檔案（'+title+'）');
    const limit = Number(form.dataset.limit);
    choose.title = '上傳檔案 · 單檔上限 '+(limit/1048576)+' MB，其他格式請壓縮成 ZIP';
    const info = make(box,'small');
    picker.onchange = async () => {
        const file = picker.files[0];
        picker.value = '';
        if (!file || form.inert) return;
        if (!file.size || file.size > limit) {
            message('請選擇非空白檔案，'+choose.title,true);
            return;
        }
        const part = Number(form.dataset.part);
        let id = '';
        form.inert = true;
        try {
            for (let offset = 0; offset < file.size; offset += part) {
                const end = Math.min(file.size,offset+part);
                const data = new FormData();
                data.append('name',file.name);
                data.append('size',file.size);
                data.append('offset',offset);
                data.append('id',id);
                data.append('part',file.slice(offset,end),'part.bin');
                message('上傳中 '+Math.floor(100*offset/file.size)+'% · '+file.name);
                const response = await fetch('./?view=downloads&upload=1',{
                    method:'POST',headers:{'X-CSRF-Token':form.dataset.token},body:data
                });
                if (response.status === 401 || response.status === 403) {
                    message('登入已失效，請重新登入。',true);
                    return;
                }
                const result = await response.json();
                if (!response.ok || result.received !== end || !result.id || (id && id !== result.id)) {
                    message(result.error || '分段上傳失敗，請重新選擇檔案。',true);
                    return;
                }
                id = result.id;
                if (end === file.size) {
                    if (!result.url) throw new Error('Missing file URL');
                    input.value = result.url;
                    input.dispatchEvent(new Event('input'));
                    if (caption && !caption.value.trim()) {
                        caption.value = file.name;
                        caption.dispatchEvent(new Event('input'));
                    }
                    info.textContent = file.name;
                    message('已上傳並填入網址，請儲存變更');
                }
            }
        } catch {
            message('上傳未完成，請檢查網路後重試。',true);
        } finally {
            form.inert = false;
        }
    };
    input.addEventListener('input',()=>{ info.textContent = ''; });
}
function refresh(obj) {
    change();
    draw();
    if (obj) panels.get(obj).scrollIntoView({block:'nearest'});
}
function iconButton(parent, icon, title, click, disabled = false) {
    const action = button(parent,'',click,disabled);
    action.classList.add('icon');
    action.title = title;
    action.setAttribute('aria-label',title);
    action.append(document.getElementById(icon).content.cloneNode(true));
    return action;
}
function actions(parent,list,obj,i,group=false) {
    const kind = group ? '分類' : '項目';
    function move(to) {
        list.splice(i,1);
        list.splice(to,0,obj);
        refresh(obj);
    }
    iconButton(parent,'up','上移'+kind,()=>move(i-1),i===0);
    iconButton(parent,'down','下移'+kind,()=>move(i+1),i===list.length-1);
    const remove = iconButton(parent,'trash','刪除'+kind,()=>{
        const name = group ? obj.title : obj.name;
        if (!confirm('確定刪除「'+(name || kind)+'」'+(group ? '及其全部項目' : '')+'？儲存後才會生效。')) return;
        list.splice(i,1);
        refresh();
    });
    remove.classList.add('danger');
}
function itemTable(parent,group,index) {
    const wrap = make(parent,'div','','download-scroll');
    const table = make(wrap,'table','','data download-table');
    table.setAttribute('aria-label',group.title || '下載項目');
    const head = table.createTHead().insertRow();
    const columns = [['公開','visible'],['名稱','name'],['版本','version'],['下載網址','url'],['簡介','summary'],['操作','controls']];
    for (const [name,cls] of columns) make(head,'th',name,cls).scope = 'col';
    const body = table.createTBody();
    const compact = () => table.classList.toggle('compact',group.grid);
    compact();
    if (!group.items.length) {
        const empty = body.insertRow().insertCell();
        empty.colSpan = columns.length;
        empty.textContent = '暫無下載項目';
    }
    group.items.forEach((item,i)=>{
        const row = body.insertRow();
        row.className = 'item';
        panels.set(item,row);
        const cells = {};
        for (const [,key] of columns) {
            cells[key] = row.insertCell();
            cells[key].className = key;
        }
        field(cells.visible,item,'visible','公開','checkbox');
        field(cells.name,item,'name','名稱');
        field(cells.version,item,'version','版本');
        downloadLink(cells.url,item,'url','下載網址');
        field(cells.summary,item,'summary','簡介','textarea');
        const tools = make(cells.controls,'div','','tools');
        const detail = body.insertRow();
        detail.id = 'links-'+index+'-'+i;
        const cell = detail.insertCell();
        cell.colSpan = columns.length;
        const links = make(cell,'div','','link-details');
        const caption = field(links,item,'extra','附加連結文字');
        downloadLink(links,item,'extraUrl','附加網址',caption);
        field(links,item,'note','說明文字','textarea');
        downloadLink(links,item,'noteUrl','說明網址');
        const more = button(tools,'附加／說明',()=>toggle(detail.hidden));
        more.setAttribute('aria-controls',detail.id);
        function toggle(open) {
            detail.hidden = !open;
            more.setAttribute('aria-expanded',String(open));
            expanded[open ? 'add' : 'delete'](item);
        }
        toggle(expanded.has(item));
        actions(tools,group.items,item,i);
    });
    return compact;
}
function groupPanel(group,i) {
    const details = make(fields,'details');
    panels.set(group,details);
    details.open = expanded.has(group);
    details.ontoggle = () => {
        if (details.isConnected) expanded[details.open ? 'add' : 'delete'](group);
    };
    const title = make(details,'summary');
    const settings = make(details,'div','','group-settings');
    const update = () => {
        title.textContent = (group.title || '新分類')+'（'+group.items.length+'）'+(group.visible ? '' : ' · 未公開');
    };
    update();
    field(settings,group,'title','分類名稱','text',update);
    field(settings,group,'intro','分類說明','textarea');
    const bar = make(details,'div','','group-bar');
    field(bar,group,'visible','公開','checkbox',update);
    field(bar,group,'grid','前台四欄排列','checkbox',()=>compact());
    actions(bar,state.page.groups,group,i,true);
    button(bar,'新增下載',()=>{
        const item = {name:'',url:'',visible:true};
        group.items.unshift(item);
        expanded.add(group);
        refresh(item);
        panels.get(item).querySelector('.name input').focus();
    }).classList.add('add-item');
    const compact = itemTable(details,group,i);
}
function draw() {
    fields.replaceChildren();
    field(fields,state.page,'intro','頁首說明','textarea');
    state.page.groups.forEach(groupPanel);
    field(fields,state.page,'footer','頁尾說明','textarea');
}
document.getElementById('add-group').onclick = () => {
    const group = {title:'',intro:'',visible:true,grid:false,items:[]};
    state.page.groups.push(group);
    expanded.add(group);
    refresh(group);
};
form.addEventListener('invalid',event=>{
    for (let el=event.target.parentElement; el; el=el.parentElement) {
        if (el.tagName === 'DETAILS') el.open = true;
    }
},true);
window.addEventListener('beforeunload',event=>{
    if (dirty || form.inert) { event.preventDefault(); event.returnValue = ''; }
});
form.onsubmit = async event => {
    event.preventDefault();
    if (form.inert) return;
    form.inert = true;
    message('儲存中…');
    try {
        const response = await fetch('./?view=downloads',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-CSRF-Token':form.dataset.token},
            body:JSON.stringify(state)
        });
        const result = await response.json();
        if (!response.ok || !result.revision) {
            message(result.error || '儲存失敗，請稍後再試。',true);
            return;
        }
        state.revision = result.revision;
        dirty = false;
        message('已儲存，前台已更新');
    } catch {
        message('儲存未確認，請檢查網路和登入狀態。',true);
    } finally {
        form.inert = false;
    }
};
draw();
