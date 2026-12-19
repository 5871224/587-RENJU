import {app,el,article,link,rich,videoID} from './view.js?v=20261219e'
import {moveBlock} from '/Sched/assets/block-editor-v1.js?v=20261219b'
import {mountBoard,legacy,readGame,emptyBoard} from './board.js'

const types={section:'區塊',text:'文字',heading:'標題',board:'互動棋盤',image:'圖片',table:'表格',line:'分隔線',fold:'摺疊內容',video:'影片'}
const icons={編輯:'M4 20l4-1L20 7l-3-3L5 16zM14 7l3 3',複製:'M9 9h11v12H9zM15 6V3H3v12h3',刪除:'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7M14 10v7',拖曳:'M9 5h.1M15 5h.1M9 12h.1M15 12h.1M9 19h.1M15 19h.1'}
let data,doc,timer,dirty=false,pending,status,query='',uploading=0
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
// Use the same row controls for articles and categories. The server confirms
// the original order before accepting a new one.
function managementTable(labels){
  const sheet=el('div','sheet'),table=el('table','data manageTable'),head=el('thead'),titles=el('tr'),body=el('tbody')
  for(const label of labels){
    const th=el('th','',label)
    th.scope='col';titles.append(th)
  }
  head.append(titles);table.append(head,body);sheet.append(table)
  return {sheet,body}
}
function sortGrip(row,label,move){
  const handle=btn('拖曳',()=>{})
  handle.classList.add('sortGrip')
  handle.onclick=null
  handle.title='拖曳排序，或按 ↑ ↓ 移動'
  handle.setAttribute('aria-label','排序 '+label)
  handle.setAttribute('aria-keyshortcuts','ArrowUp ArrowDown')
  let target=null,frame=0,pointer=null,y=0
  function locate(){
    const pane=row.closest('.sheet'),rect=pane.getBoundingClientRect()
    const delta=y<rect.top+45?-8:y>rect.bottom-24?8:0
    if(delta)pane.scrollTop+=delta
    const rows=[...row.parentElement.rows]
    const next=rows.find(r=>r.getBoundingClientRect().bottom>y)||rows.at(-1)
    target?.classList.remove('placeBefore','placeAfter')
    target=next
    if(next!==row)next.classList.add(next.rowIndex<row.rowIndex?'placeBefore':'placeAfter')
    frame=requestAnimationFrame(locate)
  }
  handle.onpointerdown=e=>{
    if(e.button!==0||pointer!==null)return
    pointer=e.pointerId;y=e.clientY
    handle.setPointerCapture(pointer)
    row.classList.add('dragging')
    locate()
  }
  handle.onpointermove=e=>{if(pointer===e.pointerId)y=e.clientY}
  handle.onpointerup=handle.onlostpointercapture=handle.onpointercancel=e=>{
    if(pointer!==e.pointerId)return
    if(e.type==='pointerup'){y=e.clientY;cancelAnimationFrame(frame);locate()}
    cancelAnimationFrame(frame);pointer=null
    row.classList.remove('dragging')
    target?.classList.remove('placeBefore','placeAfter')
    if(e.type==='pointerup'&&target&&target!==row)move(row.sectionRowIndex,target.sectionRowIndex)
    target=null
  }
  handle.onkeydown=e=>{
    if(!['ArrowUp','ArrowDown'].includes(e.key))return
    e.preventDefault()
    move(row.sectionRowIndex,row.sectionRowIndex+(e.key==='ArrowUp'?-1:1))
  }
  return handle
}
async function reorder(kind,records,shown,from,to,render,sheet){
  if(sheet.inert||to<0||to>=shown.length||from===to)return
  const before=records.map(v=>v.id),subset=shown.slice()
  moveBlock(subset,from,to)
  const selected=new Set(shown)
  let i=0
  const ordered=records.map(v=>selected.has(v)?subset[i++]:v)
  const focus=sheet.contains(document.activeElement)
  sheet.inert=true
  try{
    await api('order',{kind,before,ids:ordered.map(v=>v.id)})
    records.splice(0,records.length,...ordered)
    render()
    sheet.inert=false
    if(focus)sheet.querySelectorAll('.sortGrip')[to]?.focus({preventScroll:true})
  }catch(e){handle(e)}finally{sheet.inert=false}
}
async function list(){
  const next=await api('list')
  data=next;doc=null
  const search=field('搜尋教學',query,v=>{query=v;render()})
  const {sheet,body}=managementTable(['排序','分類','教學名稱','發布','棋盤','操作'])
  const create=()=>{if(!data.cats.length)return categories();openDoc({title:'',category:data.cats[0].id,visible:false,blocks:[]})}
  const barTop=bar(el('h1','','教學管理'),search,btn('分類管理',categories),link('預覽目錄'),btn('新增教學',create,'primary'))
  barTop.classList.add('manageHead')
  const empty=el('p','empty')
  app.replaceChildren(barTop,sheet,empty)
  function render(){
    const shown=data.items.filter(a=>a.title.includes(query))
    const order=(i,j)=>reorder('article',data.items,shown,i,j,render,sheet)
    const rows=shown.map(a=>{
      const row=el('tr')
      function cell(...nodes){const td=el('td');td.append(...nodes);row.append(td)}
      cell(sortGrip(row,a.title,order))
      cell(data.cats.find(c=>c.id==a.category)?.name||'')
      cell(a.title||'未命名教學')
      cell(publishSwitch(a.visible,async visible=>{
        await api('visible',{id:a.id,ver:a.ver,visible})
        a.visible=visible;a.ver=Number(a.ver)+1
      }))
      cell(String(a.boards))
      cell(bar(
        btn('編輯',async()=>openDoc(await api('article',{id:a.id}))),
        btn('複製',async()=>{const v=await api('article',{id:a.id});openDoc({...v,id:0,ver:0,visible:false,title:v.title+'（複製）'});changed()}),
        btn('刪除',async()=>{
          if(!confirm('確定刪除「'+(a.title||'未命名教學')+'」？刪除後會停止公開，無法在後台還原。'))return
          data=await api('delete',{id:a.id,ver:a.ver})
          render()
        },'danger')))
      return row
    })
    body.replaceChildren(...rows)
    sheet.hidden=!rows.length;empty.hidden=!!rows.length
    empty.textContent=query?'找不到符合的教學':'尚未建立教學，請按「新增教學」。'
  }
  function categories(){
    const d=popup('分類管理')
    d.classList.add('categoryDialog')
    const {sheet,body}=managementTable(['排序','分類名稱','教學數','操作'])
    d.firstElementChild.lastChild.before(btn('新增分類',()=>edit(),'primary'))
    const empty=el('p','empty','尚未建立分類，請按「新增分類」。')
    d.append(sheet,empty)
    async function save(op,params){
      data=await api(op,params)
      draw();render()
    }
    function edit(c){
      const form=popup(c?'編輯分類':'新增分類')
      const input=field('分類名稱',c?.name,()=>{})
      input.maxLength=100
      const submit=btn('儲存',async()=>{
        if(!input.value.trim()){input.focus();throw Error('請輸入分類名稱')}
        await save('category',{id:c?.id,name:input.value.trim()})
        form.close()
      },'primary')
      input.onkeydown=e=>{if(e.key==='Enter'&&!e.isComposing){e.preventDefault();submit.click()}}
      form.append(bar(input,submit));input.focus();input.select()
    }
    function draw(){
      const order=(i,j)=>reorder('category',data.cats,data.cats,i,j,draw,sheet)
      const rows=data.cats.map(c=>{
        const row=el('tr'),sort=el('td'),actions=el('td')
        const count=data.items.filter(a=>a.category==c.id).length
        sort.append(sortGrip(row,c.name,order))
        actions.append(bar(btn('編輯',()=>edit(c)),btn('刪除',async()=>{
          if(confirm('刪除分類「'+c.name+'」？'))await save('removeCategory',{id:c.id})
        },'danger')))
        row.append(sort,el('td','name',c.name),el('td','',count),actions)
        return row
      })
      body.replaceChildren(...rows)
      sheet.hidden=!rows.length;empty.hidden=!!rows.length
    }
    draw()
  }
  render()
}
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
  doc=value;dirty=false
  status=el('small')
  status.onclick=()=>flush().catch(handle)
  const categories=select(data.cats.map(c=>[c.id,c.name]),doc.category,v=>{doc.category=+v;changed()},'分類')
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
    try{await flush();await list();observer.disconnect()}finally{app.inert=false}
  }
  const toggle=publishSwitch(doc.visible,async visible=>{
    if(visible&&(!doc.title.trim()||!doc.blocks.length))throw Error('請先填寫教學名稱並新增區塊')
    const old=doc.visible
    doc.visible=visible
    changed()
    try{await flush()}catch(e){doc.visible=old;throw e}
  })
  const top=bar(btn('← 列表',leave),categories,toggle,
    btn('匯入',()=>importBlocks(rows=>adapter.append(rows.map(convert)))),
    btn('預覽',()=>popup('預覽').append(article(doc))),
    btn('新增區塊',()=>adapter.add(),'primary'),status)
  app.replaceChildren(top,paper)
  paint()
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
