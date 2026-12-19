'use strict';
const state = JSON.parse(document.getElementById('initial').textContent);
const form = document.getElementById('download-form');
const fields = document.getElementById('fields');
const feedback = document.getElementById('status');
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
    const box = make(parent,'label',label,check ? 'check' : '');
    const input = make(box,type === 'textarea' ? 'textarea' : 'input');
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
    const choose = button(box,'上傳檔案',()=>picker.click());
    choose.setAttribute('aria-label','上傳檔案（'+title+'）');
    const limit = Number(form.dataset.limit);
    choose.title = '單檔上限 '+(limit/1048576)+' MB，其他格式請壓縮成 ZIP';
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
function panel(parent, list, obj, i, group) {
    const details = make(parent,'details');
    panels.set(obj,details);
    details.open = expanded.has(obj);
    details.ontoggle = () => {
        if (details.isConnected) expanded[details.open ? 'add' : 'delete'](obj);
    };
    const title = make(details,'summary');
    const tools = make(details,'div','','tools');
    const key = group ? 'title' : 'name';
    const kind = group ? '分類' : '項目';
    const update = () => {
        title.textContent = (i+1)+'．'+(obj[key] || '新'+kind)+(group ? '（'+obj.items.length+'）' : '')+(obj.visible ? '' : ' · 未公開');
    };
    update();
    field(tools,obj,'visible','公開','checkbox',update);
    if (group) field(tools,obj,'grid','四欄排列（只顯示名稱與下載連結）','checkbox');
    function move(to) {
        list.splice(i,1);
        list.splice(to,0,obj);
        refresh(obj);
    }
    button(tools,'上移',()=>move(i-1),i===0);
    button(tools,'下移',()=>move(i+1),i===list.length-1);
    const remove = button(tools,'',()=>{
        if (!confirm('確定刪除「'+(obj[key] || kind)+'」'+(group ? '及其全部項目' : '')+'？儲存後才會生效。')) return;
        list.splice(i,1);
        refresh();
    });
    remove.classList.add('danger');
    remove.title = '刪除'+kind;
    remove.setAttribute('aria-label',remove.title);
    remove.append(document.getElementById('trash').content.cloneNode(true));
    const grid = make(details,'div','','fields');
    field(grid,obj,key,group ? '分類名稱' : '名稱','text',update);
    if (group) {
        field(grid,obj,'intro','分類說明','textarea');
        obj.items.forEach((item,j)=>panel(details,obj.items,item,j,false));
        button(details,'新增下載',()=>{
            const item = {name:'',url:'',visible:true};
            obj.items.push(item);
            expanded.add(obj);
            expanded.add(item);
            refresh(item);
        });
    } else {
        downloadLink(grid,obj,'url','下載網址（/program/… 或 https://…）');
        field(grid,obj,'version','版本');
        field(grid,obj,'summary','簡介','textarea');
        const caption = field(grid,obj,'extra','附加連結文字');
        downloadLink(grid,obj,'extraUrl','附加網址',caption);
        field(grid,obj,'note','說明文字','textarea');
        downloadLink(grid,obj,'noteUrl','說明網址');
    }
}
function draw() {
    fields.replaceChildren();
    field(fields,state.page,'intro','頁首說明','textarea');
    state.page.groups.forEach((group,i)=>panel(fields,state.page.groups,group,i,true));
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
