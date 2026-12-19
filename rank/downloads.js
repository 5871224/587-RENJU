(() => {
'use strict';
const state = JSON.parse(document.getElementById('initial').textContent);
const form = document.getElementById('download-form');
const feedback = document.getElementById('status');
const table = form.querySelector('table');
const body = table.tBodies[0];
let groups = state.page.groups;
const endpoint = './?view=site-resources';
const folder = '/program/0/';
function displayLink(url) {
    if (!url.startsWith(folder)) return url;
    const name = url.slice(folder.length);
    try { return decodeURIComponent(name); } catch { return name; }
}
function linkLabel(url) {
    if (url.startsWith('/download-file.php?')) {
        const filename = new URLSearchParams(url.split('?')[1]).get('file');
        if (filename) return filename;
    }
    return displayLink(url);
}
function programUrl(value) {
    const url = value.trim();
    if (/^https?:\/\//i.test(url) || url.startsWith('/download-file.php?id=')) return url;
    const filename = displayLink(url);
    if (!filename || /[\/\\\x00-\x1f]/.test(filename) || /^\.+$/.test(filename)) {
        throw new Error('請輸入檔名或完整網址。');
    }
    return folder+encodeURIComponent(filename);
}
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
function field(parent,obj,key,label,type='text') {
    const input = make(parent,type==='textarea'?'textarea':'input');
    input.setAttribute('aria-label',label);
    if (type==='textarea') input.rows=1;
    else input.type=type;
    input.value = obj[key] || '';
    input.placeholder = label;
    input.required = ['title','name','url'].includes(key);
    input.oninput = ()=>{ obj[key]=input.value; change(); };
    return input;
}
function downloadLink(parent, obj, key, title) {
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
                    throw new Error('登入已失效或沒有上傳權限，請重新登入。');
                }
                if (response.status === 413) throw new Error('伺服器拒收檔案分段（413）。');
                if (!response.headers.get('content-type')?.includes('application/json')) {
                    throw new Error('上傳伺服器未回傳有效結果（HTTP '+response.status+'）。');
                }
                const result = await response.json();
                if (!response.ok || result.received !== end || !result.id || (id && id !== result.id)) {
                    throw new Error(result.error || '分段上傳失敗，請重新選擇檔案。');
                }
                id = result.id;
                if (end === file.size) {
                    const url = result.url;
                    if (typeof url !== 'string' || !(url.startsWith(folder) || /^\/download-file\.php\?id=[a-f0-9]{32}(?:&file=.+)?$/.test(url))) {
                        throw new Error('伺服器未回傳有效的下載連結。');
                    }
                    input.value = url;
                    input.title = result.filename || displayLink(url);
                    obj[key] = url;
                    change();
                    message('已填入下載連結，請按勾勾儲存');
                }
            }
        } catch (error) {
            const reason = error instanceof TypeError ? '連線中斷，請重新選擇檔案。' : error instanceof SyntaxError ? '伺服器回應格式有誤。' : error.message;
            message(reason+' 原連結未變更。',true);
        } finally {
            form.inert = false;
        }
    };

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
let categoryEdit = null;
function begin(activeRow = null) {
    table.dataset.editing = '1';
    if (!categoryEdit) unmerge();
    document.getElementById('add-item').disabled = true;
    document.getElementById('add-group').disabled = true;
    table.tHead.inert = true;
    for (const row of body.rows) row.inert = row !== activeRow;
}
function finishButtons(parent) {
    const save = iconButton(parent,'save','儲存',null);
    save.type = 'submit';
    iconButton(parent,'cancel','取消',()=>{
        dirty = false;
        if (rowEdit) closeRow();
        else cancelRename();
    });
}
function closeRow() {
    const {row,group,index} = rowEdit;
    rowEdit = null;
    delete table.dataset.editing;
    table.tHead.inert = false;
    for (const entry of body.rows) entry.inert = false;
    document.getElementById('add-item').disabled = !groups.length;
    document.getElementById('add-group').disabled = false;
    if (index < 0) row.parentElement.remove();
    else {
        row.classList.remove('rank-inline-create-row');
        row.replaceChildren();
        renderRow(row,group,index);
        row.querySelector('[aria-label="修改"]').focus({preventScroll:true});
    }
    merge();
    window.dispatchEvent(new Event('rank-table-resize'));
}
function submission() {
    if (!rowEdit && !categoryEdit) return structuredClone(state);
    const payload = structuredClone(state);
    if (categoryEdit) {
        const title = categoryEdit.draft.title.trim();
        if (!title) throw new Error('請填寫分類名稱');
        if (groups.some(g=>g!==categoryEdit.group && g.title===title)) throw new Error('分類名稱已存在');
        if (categoryEdit.group) payload.page.groups[groups.indexOf(categoryEdit.group)].title = title;
        else payload.page.groups.unshift({key:'category-'+crypto.randomUUID(),title,intro:'',grid:false,items:[]});
    } else {
        const {group,index,item} = rowEdit;
        const list = payload.page.groups[groups.indexOf(group)].items;
        const saved = {...item, url:programUrl(item.url),name:item.name.trim()};
        if (index<0) list.unshift(saved);
        else list[index]=saved;
    }
    return payload;
}
async function save(input = null) {
    if (form.inert) return;
    form.inert = true;
    try {
        const payload = input ?? submission();
        const response = await fetch(endpoint,{
            method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':form.dataset.token},
            body:JSON.stringify(payload)
        });
        const result = await response.json();
        if (!response.ok || !result.revision) throw new Error(result.error || '儲存失敗');
        Object.assign(state,{revision:result.revision,page:result.page});
        groups = state.page.groups;
        dirty = false;
        window.RankAdminScroll.update(renderList);
        message('資料已更新');
    } finally {
        form.inert = false;
    }
}
form.onsubmit = event=>{
    event.preventDefault();
    save().catch(e=>message(e.message,true));
};
window.addEventListener('beforeunload',event=>{
    if (dirty) { event.preventDefault(); event.returnValue = ''; }
});
function edit(group,index,row = null) {
    begin(row);
    if (!row) {
        const newBody = table.createTBody();
        table.insertBefore(newBody,body);
        row = newBody.insertRow();
    }
    const item = index < 0 ? {name:'',url:'',version:'',summary:''} : {...group.items[index]};
    item.url = displayLink(item.url);
    rowEdit = {row,group,index,item};
    row.replaceChildren();
    row.classList.add('rank-inline-create-row');
    const grid = ()=>row.insertCell();
    grid().textContent = group.title;
    grid().textContent = '—';
    const name = field(grid(),item,'name','名稱');
    downloadLink(grid(),item,'url','檔名或網址');
    field(grid(),item,'version','語言／版本');
    field(grid(),item,'summary','介紹','textarea');
    const bar = grid();
    bar.className = 'actions-cell rank-inline-create-actions';
    finishButtons(bar);
    merge();
    name.focus({preventScroll:true});
    row.scrollIntoView({block:'nearest',inline:'nearest'});
    window.dispatchEvent(new Event('rank-table-resize'));
}
function rename(group,cell) {
    const row = cell.parentElement;
    const draft = {title:group?.title || ''};
    categoryEdit = {cell,group,draft,original:cell.firstElementChild};
    begin(row);
    for (const other of row.cells) if (other!==cell) other.inert=true;
    const box = document.createElement('div');
    box.className='category-edit';
    cell.replaceChildren(box);
    const input = field(box,draft,'title','分類名稱');
    input.maxLength=80;
    input.onkeydown = event=>{
        if (event.key==='Escape' && !event.isComposing) {event.preventDefault();cancelRename();}
    };
    finishButtons(box);
    input.select();
}
function cancelRename() {
    const {cell,original}=categoryEdit;
    if (categoryEdit.group) {
        cell.replaceChildren(original);
        for (const other of cell.parentElement.cells) other.inert=false;
    } else cell.closest('tbody').remove();
    for (const row of body.rows) row.inert=false;
    categoryEdit=null;
    dirty=false;
    delete table.dataset.editing;
    table.tHead.inert=false;
    document.getElementById('add-item').disabled = !groups.length;
    document.getElementById('add-group').disabled = false;
}
document.getElementById('add-group').onclick = ()=>{
    const section = table.createTBody();
    table.insertBefore(section,body);
    const row = section.insertRow();
    const category = row.insertCell();
    for (let i=1; i<7; i++) row.insertCell();
    rename(null,category);
    row.scrollIntoView({block:'nearest'});
};
document.getElementById('add-item').onclick = ()=>edit(groups[0],-1);
function renderRow(row,group,i) {
    const item = group.items[i];
    row.dataset.resourceId = groups.indexOf(group)+':'+i;
    row.dataset.resourceCategory = groups.indexOf(group);
    const category = row.insertCell();
    category.className = 'resource-category';
    category.textContent = group.title;
    const label = make(category,'div','','category-label');
    label.append(document.getElementById('drag').content.cloneNode(true));
    label.append(category.firstChild);
    const grip = label.querySelector('button');
    grip.dataset.groupHandle = '1';
    grip.title = '拖曳整個分類';
    grip.setAttribute('aria-label','拖曳分類 '+group.title);
    iconButton(label,'edit','修改分類名稱',()=>rename(group,category));
    if (!item) {
        iconButton(label,'trash','刪除分類',async()=>{
            if (group.items.length || !confirm('確定要刪除分類「'+group.title+'」嗎？')) return;
            try { await save({revision:state.revision,deleteCategory:group.key}); }
            catch(e) { message(e.message,true); }
        });
        for (let n=0;n<6;n++) row.insertCell();
        row.cells[2].textContent='可拖曳項目至此';
        return;
    }
    const handle = row.insertCell();
    handle.className = 'resource-drag-cell';
    handle.append(document.getElementById('drag').content.cloneNode(true));
    const description = item.html ? item.summary.replace(/<br\s*\/?>|<\/p>/gi,'\n').replace(/<[^>]*>/g,'').trim() : item.summary;
    const values = [item.name+(item.visible === false ? '（隱藏）' : ''),
        linkLabel(item.url),item.version,description];
    values.forEach((value,column)=>{
        const cell = row.insertCell();
        if (column === 1 && /^(?:https?:\/\/|\/(?!\/))/i.test(item.url)) {
            const link = make(cell,'a',value,'resource-link');
            link.href = item.url;
            link.title = value;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            if (item.url.startsWith(folder) || item.url.startsWith('/download-file.php?id=')) {
                link.download = '';
                link.removeAttribute('target');
            }
        } else {
            cell.textContent = value;
            cell.title = value;
        }
    });
    const actions = row.insertCell();
    actions.className = 'actions-cell';
    iconButton(actions,'edit','修改',()=>edit(group,i,row));
    iconButton(actions,'trash','刪除',async()=>{
        if (!confirm('確定要刪除「'+item.name+'」嗎？')) return;
        const payload = structuredClone(state);
        payload.page.groups[groups.indexOf(group)].items.splice(i,1);
        try { await save(payload); }
        catch(e) { message(e.message,true); }
    });
}
function unmerge() {
    for (const row of body.rows) {
        row.cells[0].rowSpan = 1;
        row.cells[0].hidden = false;
    }
}
function merge() {
    unmerge();
    let first;
    for (const row of body.rows) {
        if (row.hidden) continue;
        if (row.classList.contains('rank-inline-create-row')) { first=null; continue; }
        if (first && first.dataset.resourceCategory === row.dataset.resourceCategory) {
            row.cells[0].hidden = true;
            first.cells[0].rowSpan++;
        } else first = row;
    }
}
let tools;
function renderList() {
    rowEdit = categoryEdit = null;
    delete table.dataset.editing;
    table.tHead.inert = false;
    document.getElementById('add-group').disabled = false;
    document.getElementById('add-item').disabled = !groups.length;
    for (const section of Array.from(table.tBodies)) if (section !== body) section.remove();
    body.replaceChildren();
    groups.forEach(group=>{
        if (!group.items.length) renderRow(body.insertRow(),group,-1);
        else group.items.forEach((_,i)=>renderRow(body.insertRow(),group,i));
    });
    document.getElementById('empty').hidden = !!body.rows.length;
    tools?.refresh({reindex:true});
}
renderList();
tools = window.RankTableTools.enhance(table,{onChange(visible,sort) {
    const shown = new Set(visible);
    for (const row of body.rows) row.hidden = !shown.has(row);
    const buckets = new Map();
    for (const row of visible) {
        const key = Number(row.dataset.resourceCategory);
        if (!buckets.has(key)) buckets.set(key,[]);
        buckets.get(key).push(row);
    }
    const keys = Array.from(buckets.keys());
    if (sort.column !== 0) keys.sort((a,b)=>a-b);
    for (const key of keys) body.append(...buckets.get(key));
    merge();
    window.dispatchEvent(new Event('rank-table-resize'));
}});
window.bindResourceDrag(table,async (source,target,whole,after)=>{
    if (table.dataset.editing) return;
    const from = Number(source.dataset.resourceCategory);
    const to = Number(target.dataset.resourceCategory);
    const payload = structuredClone(state);
    const draft = payload.page.groups;
    const list = whole ? draft : draft[from].items;
    const destination = whole ? draft : draft[to].items;
    const a = whole ? from : Number(source.dataset.resourceId.split(':')[1]);
    const b = whole ? to : Number(target.dataset.resourceId.split(':')[1]);
    if (a<0 || (list===destination && a===b)) return;
    const item = list.splice(a,1)[0];
    const slot = b<0 ? 0 : b + Number(after) - Number(list===destination && a<b);
    destination.splice(slot,0,item);
    try { await save(payload); }
    catch (e) { message(e.message,true); }
});
})();
