(() => {
'use strict';
const state = JSON.parse(document.getElementById('initial').textContent);
const form = document.getElementById('download-form');
const fields = document.getElementById('fields');
const feedback = document.getElementById('status');
const table = form.querySelector('table');
const body = table.tBodies[0];
const groups = state.page.groups;
const endpoint = './?view=site-resources';
const programs = groups.filter(g=>!g.site);
const folder = '/program/0/';
function displayLink(url) {
    if (!url.startsWith(folder)) return url;
    const name = url.slice(folder.length);
    try { return decodeURIComponent(name); } catch { return name; }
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
                    input.value = displayLink(result.url);
                    input.dispatchEvent(new Event('input'));

                    message('已填入下載網址，請按儲存');
                }
            }
        } catch {
            message('上傳未完成，請檢查網路後重試。',true);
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
function begin(activeRow = null) {
    table.dataset.editing = '1';
    unmerge();
    document.getElementById('add-item').disabled = true;
    document.getElementById('add-program').disabled = true;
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
    document.getElementById('add-program').disabled = !programs.length;
    document.getElementById('settings').disabled = false;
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
    if (!rowEdit) return state;
    const {group,index,target,item} = rowEdit;
    for (const key of Object.keys(item)) {
        if (typeof item[key] === 'string') item[key] = item[key].trim();
    }
    const payload = structuredClone(state);
    const saved = {...item};
    if (!group.site) saved.url = programUrl(item.url);
    const source = payload.page.groups[groups.indexOf(group)].items;
    if (index >= 0 && group === target) source[index] = saved;
    else {
        if (index >= 0) source.splice(index,1);
        payload.page.groups[groups.indexOf(target)].items.unshift(saved);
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
            state.sitesStamp = result.sitesStamp;
            if (!rowEdit.group.site) rowEdit.item.url = programUrl(rowEdit.item.url);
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
    const item = index < 0 ? {name:'',url:'',version:'',summary:'',position:0} : {...group.items[index]};
    if (!group.site) item.url = displayLink(item.url);
    else item.visible ??= true;
    rowEdit = {row,group,index,target:group,item};
    row.replaceChildren();
    row.classList.add('rank-inline-create-row');
    const grid = ()=>row.insertCell();
    make(grid(),'span',index < 0 ? '自動產生' : '—','rank-inline-auto');
    const categories = groups.filter(g=>!!g.site===!!group.site);
    const category = grid();
    select(category,'分類',categories.map(g=>g.title),categories.indexOf(group),i=>{
        rowEdit.target = categories[i];
    });
    if (group.site) select(category,'網站顯示',['顯示','隱藏'],item.visible ? 0 : 1,i=>item.visible=i===0);
    const name = field(grid(),item,'name','名稱');
    if (group.site) field(grid(),item,'url','連結網址');
    else downloadLink(grid(),item,'url','檔名或網址');
    field(grid(),item,'version',group.site ? '語言' : '版本');
    field(grid(),item,'summary','介紹','textarea');
    const bar = grid();
    bar.className = 'actions-cell rank-inline-create-actions';
    finishButtons(bar);
    merge();
    name.focus({preventScroll:true});
    row.scrollIntoView({block:'nearest',inline:'nearest'});
    window.dispatchEvent(new Event('rank-table-resize'));
}
function settings() {
    begin();
    fields.replaceChildren();
    const panel = make(fields,'div','','edit-panel');
    make(panel,'h3','下載頁設定');
    field(panel,state.page,'intro','頁首說明','textarea');
    groups.forEach((group,i)=>{
        if (group.site) return;
        const line = make(panel,'div','','group-line');
        field(line,group,'title','分類名稱');
        field(line,group,'intro','分類說明','textarea');
        field(line,group,'grid','前台四欄排列','checkbox');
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
        groups.push({title:'',intro:'',grid:false,items:[]});
        change();
        settings();
    });
    finishButtons(actions);
}
document.getElementById('settings').onclick = settings;
document.getElementById('add-item').onclick = ()=>edit(groups.find(g=>g.site),-1);
document.getElementById('add-program').onclick = ()=>edit(programs[0],-1);
document.getElementById('add-program').disabled = !programs.length;
function renderRow(row,group,i) {
    const item = group.items[i];
    row.dataset.resourceId = groups.indexOf(group)+':'+i;
    row.dataset.resourceCategory = groups.indexOf(group);
    const category = row.insertCell();
    category.className = 'resource-category';
    category.textContent = group.title;
    const handle = row.insertCell();
    handle.className = 'resource-drag-cell';
    handle.append(document.getElementById('drag').content.cloneNode(true));
    const description = group.site ? item.summary.replace(/<br\s*\/?>|<\/p>/gi,'\n').replace(/<[^>]*>/g,'').trim() : item.summary;
    const values = [item.name+(group.site && !item.visible ? '（隱藏）' : ''),
        group.site ? item.url : displayLink(item.url),item.version,description];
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
    const label = make(category,'div','','category-label');
    label.append(document.getElementById('drag').content.cloneNode(true));
    label.append(category.firstChild);
    const grip = label.querySelector('button');
    grip.dataset.groupHandle = '1';
    grip.title = '拖曳整個分類';
    grip.setAttribute('aria-label','拖曳分類 '+group.title);
    const actions = row.insertCell();
    actions.className = 'actions-cell';
    iconButton(actions,'edit','修改',()=>edit(group,i,row));
    iconButton(actions,'trash','刪除',async()=>{
        if (!confirm('確定要刪除「'+item.name+'」嗎？')) return;
        if (group.site) state.deleteSite = item.id;
        group.items.splice(i,1);
        try { await save(); }
        catch(e) { delete state.deleteSite;group.items.splice(i,0,item);message(e.message,true); }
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
groups.forEach(group=>group.items.forEach((_,i)=>renderRow(body.insertRow(),group,i)));
const rows = Array.from(body.rows);
window.RankTableTools.enhance(table,{onChange(visible,sort) {
    const shown = new Set(visible);
    for (const row of rows) row.hidden = !shown.has(row);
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
    const list = whole ? groups : groups[from].items;
    const a = whole ? from : Number(source.dataset.resourceId.split(':')[1]);
    const b = whole ? to : Number(target.dataset.resourceId.split(':')[1]);
    if (a===b || (!whole && from!==to)) return;
    const item = list.splice(a,1)[0];
    list.splice(b + Number(after) - Number(a<b),0,item);
    try { await save(); }
    catch (e) {
        list.splice(list.indexOf(item),1);
        list.splice(a,0,item);
        message(e.message,true);
    }
});
document.getElementById('empty').hidden = !!body.rows.length;
if (new URLSearchParams(location.search).has('saved')) {
    history.replaceState(null,'',endpoint);
    message('資料已更新');
}
})();
