import {app,el,article,link,rich,videoID} from './view.js?v=20261219legacy'
import {mountBoard,legacy,readGame,emptyBoard} from './board.js?v=20261219import'

const types={section:'區塊',text:'文字',heading:'標題',board:'互動棋盤',image:'圖片',table:'表格',line:'分隔線',fold:'摺疊內容',video:'影片'}
const icons={編輯:'M4 20l4-1L20 7l-3-3L5 16zM14 7l3 3',複製:'M9 9h11v12H9zM15 6V3H3v12h3',刪除:'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7M14 10v7',拖曳:'M6 7h12M6 12h12M6 17h12',儲存:'m5 12 4 4L19 6',取消:'m6 6 12 12M18 6 6 18'}
let data,doc,timer,dirty=false,pending,status,uploading=0
const bar=(...nodes)=>{const box=el('div','bar');box.append(...nodes);return box}
function toast(msg){
  document.querySelector('.teachToast')?.remove()
  const t=el('div','teachToast',msg);t.role='status';
  const parent=[...document.querySelectorAll('dialog[open]')].at(-1)||document.body
  parent.append(t)
  setTimeout(()=>t.remove(),3500)
}
function handle(error){toast(error.message||'操作失敗')}
async function api(op,params={}){
  const r=await fetch('teaching.php',{method:'POST',headers:{'Content-Type':'application/json','X-Teach-Token':app.dataset.token},body:JSON.stringify({op,...params})})
  if(!r.headers.get('Content-Type')?.includes('application/json'))throw Error('請確認登入狀態或檔案大小')
  const result=await r.json()
  if(!r.ok||result.error)throw Error(result.error||'儲存失敗')
  return result
}
function btn(name,fn,cls=''){
  const b=el('button','btn '+cls,name)
  b.type='button'
  if(icons[name]){
    b.classList.add('icon')
    b.title=name;b.setAttribute('aria-label',name)
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg')
    svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true')
    const path=document.createElementNS(svg.namespaceURI,'path')
    path.setAttribute('d',icons[name]);svg.append(path);b.replaceChildren(svg)
  }
  b.onclick=async()=>{
    b.disabled=true
    try{await fn()}catch(e){handle(e)}finally{b.disabled=false}
  }
  return b
}
function field(label,value,fn,type='text'){
  const input=el('input')
  input.type=type;input.placeholder=label;input.title=label;input.setAttribute('aria-label',label)
  if(type==='checkbox')input.checked=value
  else input.value=value??''
  input.oninput=()=>fn(type==='checkbox'?input.checked:input.value)
  return input
}
function select(values,value,fn,label){
  const box=el('select');box.setAttribute('aria-label',label)
  for(const [id,text] of values)box.add(new Option(text,id))
  box.value=value;box.onchange=()=>fn(box.value)
  return box
}
function popup(title){
  const d=el('dialog','lessonDialog')
  d.append(bar(el('h2','',title),btn('關閉',()=>d.close())))
  d.onclose=()=>d.remove()
  document.body.append(d);d.showModal()
  return d
}
const panel=el('section','panel lessonList')
const head=el('div','panel-head'),tools=el('div','panel-tools')
const wrap=el('div','table-wrap'),table=el('table','data resource-draggable')
table.setAttribute('data-flow-actions','')
const titles=table.createTHead().insertRow(),body=table.createTBody()
for(const name of ['分類','排序','教學名稱','發布','棋盤','操作']){
  const th=el('th','',name)
  th.scope='col'
  if(name==='排序')th.dataset.noSort='1'
  titles.append(th)
}
const addCategory=btn('新增分類',()=>{
  const row=body.insertRow(0)
  const cell=row.insertCell()
  cell.colSpan=5
  row.insertCell() // Keep the action column separate from the category form.
  rename(cell,null)
  window.scrollTo(0,0)
})
const addLesson=btn('新增教學',()=>openDoc({title:'',category:data.cats[0].id,visible:false,blocks:[]}),'primary')
addCategory.setAttribute("aria-label","新增分類")
addLesson.setAttribute("aria-label","新增教學")
tools.append(link('預覽目錄'),addCategory,addLesson)
head.append(el('h2','','教學管理'),tools)
wrap.append(table);panel.append(head,wrap)
const header=document.querySelector('.topbar')
if(header)new ResizeObserver(()=>panel.style.setProperty('--rank-sticky-top',header.offsetHeight+'px')).observe(header)

async function list(position){
  data=await api('list')
  doc=null
  render()
  app.replaceChildren(panel)
  window.RankAdminScroll.restore(position)
  window.dispatchEvent(new Event('rank-table-resize'))
}
async function changeList(op,params){
  panel.inert=true
  try{
    data=await api(op,params)
    window.RankAdminScroll.update(render)
  }finally{panel.inert=false}
}
function rename(cell,c,a){
  const input=field(a?'教學名稱':'分類名稱',a?a.title:c?.name,()=>{})
  input.maxLength=a?200:100
  const save=btn('儲存',async()=>{
    const name=input.value.trim()
    if(!name){input.focus();throw Error('請輸入'+input.placeholder)}
    if(a)await changeList('rename',{id:a.id,ver:a.ver,title:name})
    else await changeList('category',{id:c?.id,name})
  },'primary')
  const form=bar(input,save,btn('取消',render))
  form.classList.add('lessonInlineEdit')
  input.onkeydown=e=>{
    if(e.isComposing)return
    if(e.key==='Enter')save.click()
    if(e.key==='Escape')render()
  }
  table.dataset.editing='1'
  addCategory.disabled=addLesson.disabled=true
  cell.replaceChildren(form)
  for(const control of body.querySelectorAll('button,input'))if(!form.contains(control))control.disabled=true
  input.focus();input.select()
}
function grip(label,group=false){
  const button=btn('拖曳',()=>{})
  button.className='resource-drag-handle'
  button.title=group?'拖曳整個分類':'拖曳排序或移至其他分類'
  button.setAttribute('aria-label',(group?'拖曳分類 ':'排序 ')+label)
  button.setAttribute('aria-keyshortcuts','ArrowUp ArrowDown')
  if(group)button.dataset.groupHandle='1'
  return button
}
function categoryCell(cell,c,count,usedBySnapshot){
  cell.className='resource-category'
  cell.rowSpan=count||1
  const edit=btn('編輯',()=>rename(cell,c))
  edit.title='修改分類名稱';edit.setAttribute('aria-label',edit.title)
  const label=el('div','category-label')
  label.append(grip(c.name,true),el('span','',c.name),edit)
  if(!count&&!usedBySnapshot){
    const remove=btn('刪除',async()=>{
      if(confirm('刪除分類「'+c.name+'」？'))await changeList('removeCategory',{id:c.id})
    },'danger')
    remove.title='刪除分類';remove.setAttribute('aria-label',remove.title)
    label.append(remove)
  }
  cell.append(label)
}
function lessonCells(row,a){
  const sort=row.insertCell()
  sort.className='resource-drag-cell'
  if(!a){
    row.insertCell().append(el('span','emptyGroup','可拖曳教學至此'))
    for(let i=0;i<3;i++)row.insertCell()
    return
  }
  row.dataset.resourceId=a.id
  sort.append(grip(a.title))
  const cell=row.insertCell(),title=el('button','lessonName',a.title||'未命名教學')
  title.type="button"
  title.title='修改教學名稱'
  title.onclick=()=>rename(cell,null,a)
  cell.append(title)
  row.insertCell().append(publishSwitch(a.visible,async visible=>{
    await api('visible',{id:a.id,ver:a.ver,visible})
    a.visible=visible;a.ver=Number(a.ver)+1
  }))
  row.insertCell().textContent=a.boards
  row.insertCell().append(bar(
    btn('編輯',async()=>openDoc(await api('article',{id:a.id}))),
    btn('複製',async()=>{const v=await api('article',{id:a.id});openDoc({...v,id:0,ver:0,visible:false,title:v.title+'（複製）'});changed()}),
    btn('刪除',async()=>{
      if(confirm('確定刪除「'+(a.title||'未命名教學')+'」？刪除後會停止公開，無法在後台還原。'))await changeList('delete',{id:a.id,ver:a.ver})
    },'danger')))
}
function render(){
  delete table.dataset.editing
  addCategory.disabled=false
  addLesson.disabled=!data.cats.length
  body.replaceChildren()
  const groups=new Map(data.cats.map(c=>[String(c.id),[]]))
  const snapshotCategories=new Set()
  for(const a of data.items){
    groups.get(String(a.category)).push(a)
    if(a.liveCategory!=null)snapshotCategories.add(String(a.liveCategory))
  }
  for(const c of data.cats){
    const items=groups.get(String(c.id))
    for(const [index,a] of (items.length?items:[null]).entries()){
      const row=body.insertRow()
      row.dataset.resourceCategory=c.id
      const cell=row.insertCell()
      if(index===0)categoryCell(cell,c,items.length,snapshotCategories.has(String(c.id)))
      else cell.hidden=true
      lessonCells(row,a)
    }
  }
}
window.bindResourceDrag(table,async(source,target,whole,after)=>{
  const key=whole?'resourceCategory':'resourceId'
  const records=whole?data.cats:data.items
  const before=records.map(r=>String(r.id))
  const from=before.indexOf(source.dataset[key])
  if(from<0||table.dataset.editing||panel.inert)return
  const ids=before.slice(),[id]=ids.splice(from,1)
  const to=ids.indexOf(target.dataset[key])
  ids.splice(to<0?ids.length:to+Number(after),0,id)
  const params={kind:whole?'category':'article',before,ids}
  if(!whole){
    params.id=id
    params.ver=records[from].ver
    params.category=target.dataset.resourceCategory
  }
  const focus=table.contains(document.activeElement)
  try{
    await changeList('order',params)
    if(focus){
      const row=Array.from(body.rows).find(r=>r.dataset[key]===id)
      row?.cells[whole?0:1].querySelector('button')?.focus({preventScroll:true})
    }
  }catch(e){handle(e)}
})
function publishSwitch(value,save){
  const label=el('label','publishSwitch')
  const input=field('發布',!!Number(value),async next=>{
    input.disabled=true
    try{await save(next)}catch(e){input.checked=!next;handle(e)}finally{input.disabled=false}
  },'checkbox')
  input.setAttribute('role','switch')
  label.append(input,el('span'))
  if(doc)label.append('發布')
  return label
}
function changed(){
  dirty=true;status.textContent='儲存中…'
  clearTimeout(timer);timer=setTimeout(()=>flush().catch(handle),700)
}
async function flush(){
  clearTimeout(timer)
  while(pending)await pending
  if(!dirty)return
  dirty=false
  pending=api('save',{doc,id:doc.id,ver:doc.ver}).then(result=>{
    Object.assign(doc,result)
    if(!dirty)status.textContent='已自動儲存'
  }).catch(e=>{dirty=true;status.textContent='儲存失敗，點此重試';throw e}).finally(()=>pending=null)
  await pending
}
window.onbeforeunload=e=>{if(dirty||pending||uploading){e.preventDefault();e.returnValue=''}}
document.addEventListener('visibilitychange',()=>{if(document.hidden&&dirty)flush().catch(handle)})
// The brief component owns the drop and saves the new order.
function followBlockDrag(host){
  host.addEventListener('dragstart',event=>{
    if(!event.target.closest('.brief-drag-handle'))return
    const session=new AbortController()
    const options={capture:true,signal:session.signal}
    const header=document.querySelector('.topbar')
    const toolbar=host.querySelector('.brief-toolbar')
    let frame=0,speed=0,last=0,target=null
    function scroll(now){
      if(!host.isConnected)return finish()
      window.scrollBy({top:speed*Math.max(0,Math.min(40,now-last)),behavior:'instant'})
      last=now
      frame=requestAnimationFrame(scroll)
    }
    function update(y,block){
      if(target!==block){
        target?.classList.remove('dropTarget')
        target=block
        target?.classList.add('dropTarget')
      }
      const top=Math.max(0,header?.getBoundingClientRect().bottom||0)
      const bottom=Math.min(innerHeight,toolbar?.getBoundingClientRect().top??innerHeight)
      const edge=Math.min(84,Math.max(0,(bottom-top)/3))
      speed=0
      if(edge && y!=null){
        if(y<top+edge)speed=-.85*Math.min(1,(top+edge-y)/edge)
        if(y>bottom-edge)speed=.85*Math.min(1,(y-bottom+edge)/edge)
      }
      if(speed && !frame){
        last=performance.now()
        frame=requestAnimationFrame(scroll)
      }else if(!speed && frame){
        cancelAnimationFrame(frame)
        frame=0
      }
    }
    function finish(){
      update(null,null)
      session.abort()
    }
    for(const type of ['dragenter','dragover'])window.addEventListener(type,e=>{
      const block=e.target.closest?.('.brief-section-editor')
      if(block)e.preventDefault()
      update(e.clientY,block)
    },options)
    window.addEventListener('dragleave',e=>{
      if(!e.relatedTarget)update(null,null)
    },options)
    for(const type of ['drop','dragend','pagehide'])window.addEventListener(type,finish,options)
  })
}

function openDoc(value){
  const listPosition=window.RankAdminScroll.capture()
  doc=value;dirty=false
  status=el('small')
  status.onclick=()=>flush().catch(handle)
  const title=field('教學名稱',doc.title,v=>{doc.title=v;changed()})
  title.className='lessonTitle'
  const host=el('renju-brief-editor')
  const paper=el('div','renju-article lessonPaper')
  paper.append(title,host)
  const boards=new Map()
  function convert(b){
    let html=b.html||'',heading=b.title||''
    if(b.type==='board'){
      const key=crypto.randomUUID()
      boards.set(key,b)
      html='<span data-board="'+key+'">棋盤</span>'+html
    }else if(b.type==='line')html='<hr>'
    else if(b.type==='image')html='<img src="/rank/teaching.php?image='+Number(b.image)+'">'
    else if(b.type==='video'){
      const a=el('a','','觀看影片')
      if(videoID(b.url))a.href='https://youtu.be/'+videoID(b.url)
      html=a.outerHTML
    }
    else for(const [key,board] of Object.entries(b.boards||{})){
      const unique=crypto.randomUUID()
      html=html.replaceAll(key,unique);boards.set(unique,board)
    }
    return {title:heading,content_html:html}
  }
  function update(rows){
    doc.blocks=rows.map(row=>{
      const items={}
      for(const [,key] of row.html.matchAll(/data-board="([a-f0-9-]{36})"/g)){
        if(!boards.has(key))boards.set(key,{game:emptyBoard()})
        items[key]=boards.get(key)
      }
      return {type:'section',...row,boards:items}
    })
    changed()
  }
  function showBoard(key){
    const board=boards.get(key)
    if(!board)return
    const d=popup('互動棋盤')
    d.classList.add('boardDialog')
    boardFields(d,board)
    d.addEventListener('close',()=>paint(key))
  }
  function paint(key){
    for(const slot of host.querySelectorAll('.brief-rich-editor [data-board]')){
      const id=slot.dataset.board
      if(key&&id!==key)continue
      if(slot.tagName!=='SPAN'||!boards.has(id)||(!key&&slot.shadowRoot))continue
      slot.contentEditable='false';slot.title='點選編輯棋盤'
      const thumbnail=el('div')
      mountBoard(thumbnail,boards.get(id))
      const canvas=thumbnail.firstElementChild
      canvas.onclick=null
      canvas.style.cssText='display:block;width:100%;border-radius:6px'
      slot.style.maxWidth=(boards.get(id).width||430)+'px'
      const shadow=slot.shadowRoot||slot.attachShadow({mode:'open'})
      shadow.replaceChildren(canvas)
      slot.onclick=e=>{e.preventDefault();showBoard(id)}
    }
  }
  const adapter={
    rows:doc.blocks.map(convert),change:update,flush,openBoard:showBoard,
    isImage:src=>/^\/rank\/teaching\.php\?image=[1-9]\d*$/.test(src),
    upload:async data=>'/rank/teaching.php?image='+(await api('image',{data})).image
  }
  host.adapter=adapter
  followBlockDrag(host)
  const observer=new MutationObserver(records=>{if(records.some(r=>r.target.closest?.('.brief-editor-list')))paint()})
  observer.observe(host,{subtree:true,childList:true})
  const leave=async()=>{
    if(uploading||adapter.busy())throw Error('請等候上傳結束')
    app.inert=true
    try{await flush();await list(listPosition);observer.disconnect()}finally{app.inert=false}
  }
  const toggle=publishSwitch(doc.visible,async visible=>{
    if(visible&&(!doc.title.trim()||!doc.blocks.length))throw Error('請先填寫教學名稱並新增區塊')
    const old=doc.visible
    doc.visible=visible
    changed()
    try{await flush()}catch(e){doc.visible=old;throw e}
  })
  const top=bar(btn('← 列表',leave),toggle,
    btn('匯入',()=>importBlocks(rows=>adapter.append(rows.map(convert)))),
    btn('預覽',()=>popup('預覽').append(article(doc))),
    btn('新增區塊',()=>adapter.add(),'primary'),status)
  app.replaceChildren(top,paper)
  paint()
  window.dispatchEvent(new Event('rank-table-resize'))
}
async function importBlocks(append){
  const {items}=await api('list'),d=popup('從其他教學匯入')
  if(!items.some(a=>a.id!=doc.id))d.append('尚無其他教學可匯入')
  for(const a of items.filter(a=>a.id!=doc.id)){
    d.append(bar(a.title,btn('選擇區塊',async()=>{
      const v=await api('article',{id:a.id})
      const panel=popup(a.title),boxes=[]
      v.blocks.forEach((b,i)=>{
        const check=field('選取',true,()=>{},'checkbox')
        boxes.push(check);panel.append(bar(check,(i+1)+'．'+types[b.type],b.title||rich(b.html).textContent.slice(0,24)))
      })
      panel.append(btn('附加至文末',()=>{append(v.blocks.filter((b,i)=>boxes[i].checked));panel.close();d.close()}))
    })))
  }
}
function picker(accept,fn){
  const file=el('input')
  file.type='file';file.accept=accept
  file.onchange=async()=>{
    if(!file.files[0])return
    uploading++;app.inert=true
    try{await fn(file.files[0])}catch(e){handle(e)}finally{uploading--;app.inert=false;file.value=''}
  }
  return file
}
function boardFields(card,b){
  const board=el('div','board'),note=el('small')
  let draw
  function update(){
    board.style.maxWidth=(b.width||430)+'px'
    draw=mountBoard(board,b,changed)
    note.textContent=b.game.warning||''
  }
  function replace(game,raw){
    if(JSON.stringify(game).length>3000000)throw Error('棋譜過大，請先擷取需要的變化')
    if((b.game.root.children.length||b.game.board.some(Boolean))&&!confirm('替換這個區塊的棋譜？'))return
    b.game=game;b.original=raw;update();changed()
  }
  const width=field('棋盤寬度',b.width||430,v=>{b.width=+v;board.style.maxWidth=v+'px';changed()},'range')
  width.min=240;width.max=800
  const hide=field('隱藏前幾手',b.hide||0,v=>{b.hide=+v;draw();changed()},'number')
  hide.min=0;hide.max=225
  const numberOffset=field('手數從差值後開始',b.numberOffset||0,v=>{b.numberOffset=+v;draw();changed()},'number')
  numberOffset.min=0;numberOffset.max=225
  card.append(bar(btn('貼上棋譜',()=>{const v=prompt('board587 move 棋譜',b.original||'');if(v)replace(legacy(v),v)}),
    picker('.lib,.5db',async f=>replace(await readGame(f))),
    select([['left','棋盤靠左'],['right','棋盤靠右'],['center','置中'],['pair','兩欄並排'],['grid','三欄並排']],b.layout||'left',v=>{b.layout=v;changed()},'排版')),
    bar('寬度',width,'編號',field('顯示編號',b.numbers!==false,v=>{b.numbers=v;draw();changed()},'checkbox'),'隱藏前',hide,'手','編號扣除',numberOffset,'顯示解說',field('顯示解說',b.comments!==false,v=>{b.comments=v;draw();changed()},'checkbox'),'操作列',field('顯示操作列',b.controls!==false,v=>{b.controls=v;changed()},'checkbox')),
    note,board)
  update()
}
try{
  if(!app.dataset.lessonEditor)throw Error('簡章編輯器尚未載入')
  await import(app.dataset.lessonEditor)
  if(!customElements.get('renju-brief-editor'))throw Error('請重新整理以載入最新編輯器')
  await list()
}catch(e){app.replaceChildren(e.message)}
