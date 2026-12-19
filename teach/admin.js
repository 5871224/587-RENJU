import {app,el,article,link,rich,videoID} from './view.js?v=20261219b'
import {moveBlock} from '/Sched/assets/block-editor-v1.js?v=20261219b'
import {mountBoard,legacy,readGame,emptyBoard} from './board.js'

const types={section:'區塊',text:'文字',heading:'標題',board:'互動棋盤',image:'圖片',table:'表格',line:'分隔線',fold:'摺疊內容',video:'影片'}
const icons={編輯:'M4 20l4-1L20 7l-3-3L5 16zM14 7l3 3',複製:'M9 9h11v12H9zM15 6V3H3v12h3',刪除:'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7M14 10v7',上移:'M6 12l6-6 6 6M12 6v14',下移:'M6 12l6 6 6-6M12 18V4',拖曳:'M5 7h14M5 12h14M5 17h14'}
let data,doc,timer,dirty=false,pending,status,trash=false,query='',uploading=0
const bar=(...nodes)=>{const box=el('div','bar');box.append(...nodes);return box}
function toast(msg){
  document.querySelector('.teachToast')?.remove()
  const t=el('div','teachToast',msg);t.role='status';document.body.append(t)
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
    svg.setAttribute('viewBox','0 0 24 24')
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
function drag(row,i,move){
  const grip=btn('拖曳',()=>{})
  grip.draggable=true
  grip.ondragstart=e=>e.dataTransfer.setData('application/x-lesson',String(i))
  row.ondragover=e=>{if(e.dataTransfer.types.includes('application/x-lesson'))e.preventDefault()}
  row.ondrop=e=>{
    const key=e.dataTransfer.getData('application/x-lesson')
    if(key!==''){e.preventDefault();e.stopPropagation();move(+key,i)}
  }
  return grip
}
async function list(){
  const next=await api('list')
  data=next;doc=null
  const search=field('搜尋教學',query,v=>{query=v;render()})
  const table=el('table','data'),body=el('tbody'),head=el('thead'),tr=el('tr')
  for(const title of ['排序','分類','系列','教學名稱','公開','棋盤','操作'])tr.append(el('th','',title))
  head.append(tr);table.append(head,body)
  const panel=el('div','sheet')
  panel.append(table)
  const create=()=>{if(!data.cats.length)return groups();openDoc({title:'',category:data.cats[0].id,series:null,visible:false,blocks:[]})}
  app.replaceChildren(bar(el('h1','','教學管理'),btn('＋ 新增教學',create,'primary'),btn('分類與系列',groups),btn(trash?'返回列表':'回收桶',()=>{trash=!trash;return list()}),link('預覽目錄'),search),panel)
  function render(){
    body.replaceChildren()
    const order=async(i,j)=>{
      const ids=data.items.map(a=>a.id)
      if(moveBlock(ids,i,j))try{await api('order',{kind:'article',ids});await list()}catch(e){handle(e)}
    }
    data.items.forEach((a,i)=>{
      if(!!Number(a.removed)!==trash||!a.title.includes(query))return
      const row=el('tr')
      function cell(...nodes){const td=el('td');td.append(...nodes);row.append(td)}
      cell(trash?'':bar(drag(row,i,order),btn('上移',()=>order(i,i-1)),btn('下移',()=>order(i,i+1))))
      cell(data.cats.find(c=>c.id==a.category)?.name||'')
      cell(data.series.find(c=>c.id==a.series)?.name||'')
      cell(a.title||'未命名教學')
      cell(trash?'':publishSwitch(a.visible,async visible=>{
        await api('visible',{id:a.id,ver:a.ver,visible});await list()
      }))
      cell(String(a.boards))
      const act=async op=>{await api(op,{id:a.id,ver:a.ver});await list()}
      cell(trash?btn('還原',()=>act('recover')):bar(
        btn('編輯',async()=>openDoc(await api('article',{id:a.id}))),
        btn('複製',async()=>{const v=await api('article',{id:a.id});openDoc({...v,id:0,ver:0,visible:false,title:v.title+'（複製）'});changed()}),
        btn('刪除',()=>confirm('移至回收桶並停止公開？')&&act('trash'),'danger')))
      body.append(row)
    })
  }
  render()
  if(data.cats.length&&!data.items.some(a=>!!Number(a.removed)===trash))app.append(el('p','',trash?'回收桶是空的':'按「新增教學」開始編輯，發布後才會出現在新版目錄。'))
  if(!data.cats.length)app.append(btn('建立第一個分類',groups))
}
function groups(){
  const d=popup('分類與系列')
  async function update(op,p){await api(op,p);d.close();await list();groups()}
  function add(kind,category){
    const name=prompt(kind==='category'?'分類名稱':'系列名稱')
    return name&&update('group',{kind,name,category})
  }
  function line(kind,a,items){
    const index=items.indexOf(a)
    const sort=delta=>{
      const ids=items.map(v=>v.id)
      if(moveBlock(ids,index,index+delta))return update('order',{kind,ids})
    }
    return bar(el(kind==='category'?'strong':'span','',a.name),
      btn('上移',()=>sort(-1)),btn('下移',()=>sort(1)),
      btn('編輯',()=>{const name=prompt('名稱',a.name);return name&&update('group',{kind,id:a.id,name})}),
      btn('刪除',()=>confirm('刪除「'+a.name+'」？')&&update('removeGroup',{kind,id:a.id}),'danger'))
  }
  d.append(btn('＋ 分類',()=>add('category'),'primary'))
  for(const c of data.cats){
    const row=line('category',c,data.cats)
    row.append(btn('＋ 系列',()=>add('series',c.id)))
    d.append(el('hr'),row)
    const series=data.series.filter(s=>s.category==c.id)
    series.forEach(s=>d.append(line('series',s,series)))
  }
}
function publishSwitch(value,save){
  const label=el('label','publishSwitch')
  const input=field('發布',!!Number(value),async next=>{
    input.disabled=true
    try{await save(next)}catch(e){input.checked=!next;handle(e)}finally{input.disabled=false}
  },'checkbox')
  input.setAttribute('role','switch')
  label.append(input,el('span'),'發布')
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
function openDoc(value){
  doc=value;dirty=false
  status=el('small')
  status.onclick=()=>flush().catch(handle)
  const categories=select(data.cats.map(c=>[c.id,c.name]),doc.category,v=>{doc.category=+v;doc.series=null;series();changed()},'分類')
  const seriesBox=el('span')
  function series(){
    const choices=data.series.filter(s=>s.category==doc.category).map(s=>[s.id,s.name])
    seriesBox.replaceChildren(select([['','無系列'],...choices],doc.series||'',v=>{doc.series=+v||null;changed()},'系列'))
  }
  series()
  const title=field('教學名稱',doc.title,v=>{doc.title=v;changed()})
  title.className='lessonTitle'
  const host=el('renju-brief-editor')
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
  const observer=new MutationObserver(records=>{if(records.some(r=>r.target.closest?.('.brief-editor-list')))paint()})
  observer.observe(host,{subtree:true,childList:true})
  const leave=async()=>{
    if(uploading||adapter.busy())throw Error('請等候上傳結束')
    app.inert=true
    try{await flush();await list();observer.disconnect()}finally{app.inert=false}
  }
  const toggle=publishSwitch(doc.visible,async visible=>{
    if(visible&&(!doc.title.trim()||!doc.blocks.length))throw Error('請先填寫教學名稱並新增區塊')
    const old=doc.visible
    doc.visible=visible
    changed()
    try{await flush()}catch(e){doc.visible=old;throw e}
  })
  const top=bar(btn('← 列表',leave),title,categories,seriesBox,toggle,
    btn('匯入',()=>importBlocks(rows=>adapter.append(rows.map(convert)))),
    btn('預覽',()=>popup('預覽').append(article(doc))),
    btn('新增區塊',()=>adapter.add(),'primary'),status)
  app.replaceChildren(top,host)
  paint()
}
async function importBlocks(append){
  const {items}=await api('list'),d=popup('從其他教學匯入')
  if(!items.some(a=>!+a.removed&&a.id!=doc.id))d.append('尚無其他教學可匯入')
  for(const a of items.filter(a=>!+a.removed&&a.id!=doc.id)){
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
  card.append(bar(btn('貼上棋譜',()=>{const v=prompt('board587 move 棋譜',b.original||'');if(v)replace(legacy(v),v)}),
    picker('.lib,.5db',async f=>replace(await readGame(f))),
    select([['left','棋盤靠左'],['right','棋盤靠右'],['center','置中'],['pair','兩欄並排'],['grid','三欄並排']],b.layout||'left',v=>{b.layout=v;changed()},'排版')),
    bar('寬度',width,'編號',field('顯示編號',b.numbers!==false,v=>{b.numbers=v;draw();changed()},'checkbox'),'隱藏前',hide,'手','操作列',field('顯示操作列',b.controls!==false,v=>{b.controls=v;changed()},'checkbox')),
    note,board)
  update()
}
try{
  if(!app.dataset.lessonEditor)throw Error('簡章編輯器尚未載入')
  await import(app.dataset.lessonEditor)
  if(!customElements.get('renju-brief-editor'))throw Error('請重新整理以載入最新編輯器')
  await list()
}catch(e){app.replaceChildren(e.message)}
