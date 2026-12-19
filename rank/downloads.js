(() => {
'use strict';
const state = JSON.parse(document.getElementById('initial').textContent);
const form = document.getElementById('download-form');
const fields = document.getElementById('fields');
const feedback = document.getElementById('status');
const table = form.querySelector('table');
const body = table.tBodies[0];
const groups = state.page.groups;
const endpoint = './?view=site-resources&tab=downloads';
let dirty = false;
let timer;
function message(text,error=false) {
    clearTimeout(timer);
    feedback.hidden = false;
    feedback.className = 'rank-toast'+(error ? ' rank-toast--error' : '');
    feedback.textContent = text;
    timer = setTimeout(()=>{ feedback.hidden = true; },error ? 6000 : 3200);
}
function change() { dirty = true; }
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
    const inline = !!parent.closest('td');
    const box = inline ? parent : make(parent,'label',label,check ? 'check' : 'edit-field');
    const input = make(box,type === 'textarea' ? 'textarea' : 'input');
    if (inline) input.setAttribute('aria-label',label);
    if (type === 'textarea') input.rows = inline ? 1 : 2;
    if (type !== 'textarea') input.type = type;
    if (check) input.checked = obj[key];
    else input.value = obj[key] || '';
    input.placeholder = check ? '' : label;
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
                const response = await fetch(endpoint+'&upload=1',{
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
                    message('已填入下載網址，請按儲存');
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
function iconButton(parent, icon, title, click, disabled = false) {
    const action = button(parent,'',click,disabled);
    action.className = 'icon-action'+(icon==='trash' ? ' icon-action--danger' : '');
    action.title = title;
    action.setAttribute('aria-label',title);
    action.append(document.getElementById(icon).content.cloneNode(true));
    return action;
}

let rowEdit = null;
function begin(activeRow = null) {
    table.dataset.editing = '1';
    document.getElementById('add-item').disabled = true;
    document.getElementById('settings').disabled = true;
    table.tHead.inert = true;
    for (const row of body.rows) row.inert = row !== activeRow;
}
function finishButtons(parent) {
    const save = button(parent,'儲存',null);
    save.type = 'submit';
    save.classList.add('primary');
    button(parent,'取消',()=>{
        dirty = false;
        if (rowEdit) closeRow();
        else location.replace(endpoint);
    });
}
function closeRow() {
    const {row,group,index} = rowEdit;
    rowEdit = null;
    delete table.dataset.editing;
    table.tHead.inert = false;
    for (const entry of body.rows) entry.inert = false;
    document.getElementById('add-item').disabled = false;
    document.getElementById('settings').disabled = false;
    if (index < 0) row.parentElement.remove();
    else {
        row.classList.remove('rank-inline-create-row');
        row.replaceChildren();
        renderRow(row,group,index);
        row.querySelector('[aria-label="修改"]').focus({preventScroll:true});
    }
    window.dispatchEvent(new Event('rank-table-resize'));
}
function submission() {
    if (!rowEdit) return state;
    const {group,index,target,item} = rowEdit;
    for (const key of Object.keys(item)) {
        if (typeof item[key] === 'string') item[key] = item[key].trim();
    }
    const payload = structuredClone(state);
    const source = payload.page.groups[groups.indexOf(group)].items;
    if (index >= 0 && group === target) source[index] = item;
    else {
        if (index >= 0) source.splice(index,1);
        payload.page.groups[groups.indexOf(target)].items.unshift(item);
    }
    return payload;
}
async function save() {
    if (form.inert) return;
    form.inert = true;
    try {
        const response = await fetch(endpoint,{
            method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':form.dataset.token},
            body:JSON.stringify(submission())
        });
        const result = await response.json();
        if (!response.ok || !result.revision) throw new Error(result.error || '儲存失敗');
        dirty = false;
        if (rowEdit && rowEdit.index >= 0 && rowEdit.group === rowEdit.target) {
            state.revision = result.revision;
            rowEdit.group.items[rowEdit.index] = rowEdit.item;
            form.inert = false;
            closeRow();
            message('資料已更新');
        } else location.replace(endpoint+'&saved=1');
    } catch (error) {
        form.inert = false;
        throw error;
    }
}
form.onsubmit = event=>{
    event.preventDefault();
    save().catch(e=>message(e.message,true));
};
window.addEventListener('beforeunload',event=>{
    if (dirty) { event.preventDefault(); event.returnValue = ''; }
});
function select(parent,label,values,index,update) {
    const box = parent.closest('td') ? parent : make(parent,'label',label,'edit-field');
    const input = make(box,'select');
    input.setAttribute('aria-label',label);
    values.forEach((text,i)=>{make(input,'option',text).value = i;});
    input.selectedIndex = index;
    input.onchange = ()=>{update(input.selectedIndex);change();};
}
function edit(group,index,row = null) {
    begin(row);
    if (!row) {
        const newBody = table.createTBody();
        table.insertBefore(newBody,body);
        row = newBody.insertRow();
    }
    const item = index < 0 ? {name:'',url:'',visible:true} : {...group.items[index]};
    rowEdit = {row,group,index,target:group,item};
    row.replaceChildren();
    row.classList.add('rank-inline-create-row');
    const grid = ()=>row.insertCell();
    make(grid(),'span',index < 0 ? '自動產生' : '—','rank-inline-auto');
    select(grid(),'分類',groups.map(g=>g.title),groups.indexOf(group),i=>{
        rowEdit.target = groups[i];
    });
    const name = field(grid(),item,'name','名稱');
    downloadLink(grid(),item,'url','下載網址');
    field(grid(),item,'version','版本');
    const intro = grid();
    field(intro,item,'summary','介紹','textarea');
    const caption = field(intro,item,'extra','附加連結文字');
    downloadLink(intro,item,'extraUrl','附加網址',caption);
    const note = grid();
    field(note,item,'note','說明文字','textarea');
    downloadLink(note,item,'noteUrl','說明網址');
    select(grid(),'顯示',['顯示','隱藏'],item.visible ? 0 : 1,i=>item.visible=i===0);
    const bar = grid();
    bar.className = 'actions-cell rank-inline-create-actions';
    finishButtons(bar);
    name.focus({preventScroll:true});
    row.scrollIntoView({block:'nearest',inline:'nearest'});
    window.dispatchEvent(new Event('rank-table-resize'));
}
function settings() {
    begin();
    fields.replaceChildren();
    const panel = make(fields,'div','','edit-panel');
    make(panel,'h3','分類及頁面說明');
    field(panel,state.page,'intro','頁首說明','textarea');
    groups.forEach((group,i)=>{
        const line = make(panel,'div','','group-line');
        field(line,group,'title','分類名稱');
        field(line,group,'intro','分類說明','textarea');
        field(line,group,'visible','顯示','checkbox');
        field(line,group,'grid','前台四欄排列','checkbox');
        function move(to) {
            groups.splice(i,1);
            groups.splice(to,0,group);
            change();
            settings();
        }
        iconButton(line,'up','上移分類',()=>move(i-1),i===0);
        iconButton(line,'down','下移分類',()=>move(i+1),i===groups.length-1);
        iconButton(line,'trash','刪除分類',()=>{
            if (!confirm('確定刪除這個分類及其 '+group.items.length+' 筆下載？')) return;
            groups.splice(i,1);
            change();
            settings();
        });
    });
    field(panel,state.page,'footer','頁尾說明','textarea');
    const actions = make(panel,'div','','edit-actions');
    button(actions,'新增分類',()=>{
        groups.push({title:'',intro:'',visible:true,grid:false,items:[]});
        change();
        settings();
    });
    finishButtons(actions);
}
document.getElementById('settings').onclick = settings;
document.getElementById('add-item').onclick = ()=>edit(groups[0],-1);
document.getElementById('add-item').disabled = !groups.length;
function renderRow(row,group,i) {
    const item = group.items[i];
    row.dataset.resourceId = i;
    row.dataset.resourceCategory = groups.indexOf(group);
    const handle = row.insertCell();
    handle.className = 'resource-drag-cell';
    handle.append(document.getElementById('drag').content.cloneNode(true));
    const values = [group.title,item.name,item.url,item.version,[item.summary,item.extra].filter(Boolean).join(' '),item.note || (item.noteUrl ? '說明' : ''),item.visible ? '顯示' : '隱藏'];
    values.forEach(value=>{
        const cell = row.insertCell();
        cell.textContent = value;
        cell.title = value;
    });
    const actions = row.insertCell();
    actions.className = 'actions-cell';
    iconButton(actions,'edit','修改',()=>edit(group,i,row));
    iconButton(actions,'trash','刪除',async()=>{
        if (!confirm('確定要刪除「'+item.name+'」嗎？')) return;
        group.items.splice(i,1);
        try { await save(); }
        catch(e) { group.items.splice(i,0,item);message(e.message,true); }
    });
}
groups.forEach(group=>group.items.forEach((_,i)=>renderRow(body.insertRow(),group,i)));
window.saveDownloadOrder = async (category,ids)=>{
    const group = groups[Number(category)];
    if (table.dataset.editing || ids.length!==group.items.length || new Set(ids).size!==ids.length) throw new Error('請重新載入後再排序');
    const order = ids.map(id=>group.items[Number(id)]);
    if (order.some(item=>!item)) throw new Error('排序資料不完整');
    group.items = order;
    await save();
};
document.getElementById('empty').hidden = !!body.rows.length;
if (new URLSearchParams(location.search).has('saved')) {
    history.replaceState(null,'',endpoint);
    message('資料已更新');
}
})();
