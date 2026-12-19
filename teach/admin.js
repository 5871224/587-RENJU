import {app,el,article,link,rich,videoID} from './view.js'
import {moveBlock,editCell,runCommand,sanitizeBriefEditorHtml} from '/Sched/assets/block-editor-v1.js'
import {mountBoard,legacy,readGame,emptyBoard} from './board.js'

const types={text:'文字',heading:'標題',board:'互動棋盤',image:'圖片',table:'表格',line:'分隔線',fold:'摺疊內容',video:'影片'}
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
  const create=()=>{if(!data.cats.length)return groups();openDoc({title:'',category:data.cats[0].id,series:null,format:{},blocks:[]})}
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
      const check=field('公開',!!Number(a.visible),async visible=>{
        try{await api('visible',{id:a.id,ver:a.ver,visible});await list()}catch(e){check.checked=!visible;handle(e)}
      },'checkbox')
      cell(a.live&&!trash?check:'草稿');cell(String(a.boards))
      const act=async op=>{await api(op,{id:a.id,ver:a.ver});await list()}
      cell(trash?btn('還原',()=>act('recover')):bar(
        btn('編輯',async()=>openDoc(await api('draft',{id:a.id}))),
        btn('複製',async()=>{const v=await api('draft',{id:a.id});openDoc({...v,id:0,ver:0,title:v.title+'（複製）'});changed()}),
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
function changed(){
  dirty=true;status.textContent='尚未儲存'
  clearTimeout(timer);timer=setTimeout(()=>flush().catch(handle),700)
}
async function flush(publish=false){
  clearTimeout(timer)
  while(pending)await pending
  if(publish&&uploading)throw Error('圖片或棋譜仍在載入')
  if(!dirty&&!publish)return
  if(publish&&doc.blocks.some(b=>b.type==='video'&&!videoID(b.url)))throw Error('請確認 YouTube 網址')
  dirty=false;status.textContent='儲存中…'
  pending=api(publish?'publish':'save',{doc,id:doc.id,ver:doc.ver}).then(result=>{
    Object.assign(doc,result)
    status.textContent=dirty?'尚未儲存':publish?'已發布':'草稿已儲存'
  }).catch(e=>{dirty=true;status.textContent='儲存失敗';throw e}).finally(()=>pending=null)
  await pending
}
window.onbeforeunload=e=>{if(dirty||pending||uploading){e.preventDefault();e.returnValue=''}}
function openDoc(value){
  doc=value;dirty=false
  status=el('small','','')
  const categories=select(data.cats.map(c=>[c.id,c.name]),doc.category,v=>{doc.category=+v;doc.series=null;series();changed()},'分類')
  const seriesBox=el('span')
  function series(){
    const choices=data.series.filter(s=>s.category==doc.category).map(s=>[s.id,s.name])
    seriesBox.replaceChildren(select([['','無系列'],...choices],doc.series||'',v=>{doc.series=+v||null;changed()},'系列'))
  }
  series()
  const title=field('教學名稱',doc.title,v=>{doc.title=v;changed()})
  title.className='lessonTitle'
  const top=bar(btn('← 列表',async()=>{if(uploading)throw Error('請等候匯入');app.inert=true;try{await flush();await list()}finally{app.inert=false}}),title,categories,seriesBox,
    btn('預設格式',format),btn('匯入',importBlocks),btn('歷史版本',historyPanel),
    btn('預覽',()=>popup('預覽').append(article(doc))),
    btn('儲存草稿',()=>{changed();return flush()}),btn('發布',async()=>{await flush(true);toast('教學已公開')},'primary'),status)
  const blocks=el('div','blocks')
  app.replaceChildren(top,blocks);renderBlocks()
}
function format(){
  const d=popup('預設格式'),f=doc.format
  function set(key,v){f[key]=v;changed()}
  d.append(bar('字型',select(['inherit','Microsoft JhengHei','serif','sans-serif'].map((v,i)=>[v,['預設','微軟正黑體','明體','黑體'][i]]),f.font||'inherit',v=>set('font',v),'字型')),
    bar('大小',select([16,18,19,20,22,24,28,32].map(i=>[i,i+' px']),f.size||19,v=>set('size',+v),'大小')),
    bar('行距',select([1.4,1.6,1.8,2,2.2].map(i=>[i,i]),f.height||1.8,v=>set('height',+v),'行距')),
    bar('字色',field('字色',f.color||'#203530',v=>set('color',v),'color'),'底色',field('底色',f.bg||'#ffffff',v=>set('bg',v),'color')))
}
async function historyPanel(){
  if(!doc.id)throw Error('尚無發布紀錄')
  const rows=await api('history',{id:doc.id}),d=popup('歷史版本')
  if(!rows.length)d.append('尚無發布紀錄')
  for(const a of rows)d.append(bar(a.created,a.title,a.author,btn('還原至草稿',async()=>{
    if(!confirm('以此版本取代目前草稿？'))return
    await flush()
    const v=await api('revision',{id:doc.id,revision:a.id})
    d.close();openDoc({...v,id:doc.id,ver:doc.ver});changed()
  })))
}
async function importBlocks(){
  const {items}=await api('list'),d=popup('從其他教學匯入')
  if(!items.some(a=>!+a.removed&&a.id!=doc.id))d.append('尚無其他教學可匯入')
  for(const a of items.filter(a=>!+a.removed&&a.id!=doc.id)){
    d.append(bar(a.title,btn('選擇區塊',async()=>{
      const v=await api('draft',{id:a.id})
      const panel=popup(a.title),boxes=[]
      v.blocks.forEach((b,i)=>{
        const check=field('選取',true,()=>{},'checkbox')
        boxes.push(check);panel.append(bar(check,(i+1)+'．'+types[b.type],b.title||rich(b.html).textContent.slice(0,24)))
      })
      panel.append(btn('附加至文末',()=>{doc.blocks.push(...v.blocks.filter((b,i)=>boxes[i].checked));panel.close();d.close();refresh()}))
    })))
  }
}
function refresh(){renderBlocks();changed()}
function renderBlocks(){
  const root=app.querySelector('.blocks')
  root.replaceChildren()
  function insert(i){
    const row=bar(btn('＋ 新增區塊',()=>{
      const d=popup('新增區塊'),choices=bar()
      Object.entries(types).forEach(([type,label])=>choices.append(btn(label,()=>{
        const b={type,html:''}
        if(type==='board')b.game=emptyBoard()
        if(type==='table')b.html='<table><tbody>'+('<tr>'+'<td><br></td>'.repeat(3)+'</tr>').repeat(3)+'</tbody></table>'
        doc.blocks.splice(i,0,b);d.close();refresh()
      })))
      d.append(choices)
    }))
    row.classList.add('insert');root.append(row)
  }
  const move=(i,j)=>{if(moveBlock(doc.blocks,i,j))refresh()}
  doc.blocks.forEach((b,i)=>{
    insert(i)
    const card=el('section','editCard')
    card.append(bar(drag(card,i,move),el('strong','',types[b.type]),btn('上移',()=>move(i,i-1)),btn('下移',()=>move(i,i+1)),
      btn('複製',()=>{doc.blocks.splice(i+1,0,structuredClone(b));refresh()}),
      btn('刪除',()=>{if(confirm('刪除此區塊？')){doc.blocks.splice(i,1);refresh()}},'danger')))
    if(['heading','fold','image'].includes(b.type))card.append(field(b.type==='image'?'圖片說明':'標題',b.title,v=>{b.title=v;changed()}))
    if(b.type==='board')boardFields(card,b)
    if(b.type==='image')imageFields(card,b)
    if(b.type==='video')card.append(field('YouTube 網址',b.url,v=>{b.url=v;changed()}))
    if(b.type==='line')card.append(el('hr'))
    if(['text','board','table','fold'].includes(b.type))editor(card,b)
    root.append(card)
  })
  insert(doc.blocks.length)
}
function editor(card,b){
  const box=rich(b.html),tools=bar()
  box.contentEditable='true';box.dataset.hint=b.type==='board'?'棋盤解說':'輸入內容…'
  box.oninput=()=>{b.html=sanitizeBriefEditorHtml(box.innerHTML);changed()}
  box.onpaste=e=>{
    e.preventDefault()
    const html=e.clipboardData.getData('text/html')
    if(html)runCommand('insertHTML',sanitizeBriefEditorHtml(html))
    else runCommand('insertText',e.clipboardData.getData('text/plain'))
  }
  box.ondrop=e=>e.preventDefault()
  function action(name,fn){
    const button=btn(name,()=>{box.focus();fn();box.oninput()})
    button.onmousedown=e=>e.preventDefault()
    tools.append(button)
  }
  for(const [label,cmd] of Object.entries({復原:'undo',重做:'redo',粗體:'bold',斜體:'italic',底線:'underline',縮排:'indent',減排:'outdent',清除:'removeFormat'}))action(label,()=>runCommand(cmd))
  action('字色',()=>{const c=prompt('色碼','#b42318');if(/^#[a-f\d]{6}$/i.test(c))runCommand('foreColor',c)})
  action('大小',()=>{const v=prompt('文字大小 1～7','4');if(/^[1-7]$/.test(v))runCommand('fontSize',v)})
  action('連結',()=>{const v=prompt('連結網址');if(/^(https?:\/\/|\/)/i.test(v))runCommand('createLink',v)})
  if(b.type==='table'){
    for(const [label,op] of Object.entries({加列:'add-row',減列:'remove-row',加欄:'add-column',減欄:'remove-column',向右合併:'merge',拆分:'split'})){
      action(label,()=>{
        const start=getSelection().anchorNode
        const cell=(start?.nodeType===1?start:start?.parentElement)?.closest('td,th')
        if(!cell||!box.contains(cell))throw Error('請先點選儲存格')
        if(op==='merge'){
          const next=cell.nextElementSibling
          if(!next||cell.colSpan+next.colSpan>12)throw Error('無法繼續合併')
          cell.colSpan+=next.colSpan;cell.append(...next.childNodes);next.remove()
        }else if(op==='split'){
          while(cell.colSpan>1){cell.colSpan--;cell.after(el('td'))}
        }else{
          if(box.querySelector('[colspan]:not([colspan="1"])'))throw Error('請先拆分合併的儲存格')
          if((op==='remove-row'&&cell.closest('table').rows.length===1)||(op==='remove-column'&&cell.parentElement.cells.length===1))throw Error('至少保留一格')
          editCell(cell,op)
        }
      })
    }
  }
  const source=el('textarea')
  source.hidden=true;source.oninput=()=>{b.html=sanitizeBriefEditorHtml(source.value);changed()}
  const toggle=btn('原始碼',()=>{
    if(source.hidden)source.value=b.html
    else box.innerHTML=sanitizeBriefEditorHtml(source.value)
    source.hidden=!source.hidden;box.hidden=tools.hidden=!source.hidden
    toggle.textContent=source.hidden?'原始碼':'視覺編輯'
  })
  card.append(tools,box,source,toggle)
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
function imageFields(card,b){
  const img=el('img'),paste=el('div','paste','在此貼上截圖')
  paste.tabIndex=0
  function update(){
    img.hidden=!b.image
    if(b.image)img.src='teaching.php?image='+Number(b.image)
    img.style.width=(b.width||100)+'%'
  }
  async function upload(file){
    if(file.size>3145728)throw Error('圖片上限 3 MB')
    const url=await new Promise((ok,fail)=>{const r=new FileReader();r.onload=()=>ok(r.result);r.onerror=fail;r.readAsDataURL(file)})
    b.image=(await api('image',{data:url.split(',')[1]})).image
    update();changed()
  }
  paste.onpaste=async e=>{
    const file=e.clipboardData.files[0]
    if(file){uploading++;app.inert=true;try{await upload(file)}catch(err){handle(err)}finally{uploading--;app.inert=false}}
  }
  const width=field('圖片寬度',b.width||100,v=>{b.width=+v;update();changed()},'range')
  width.min=10;width.max=100
  card.append(bar(picker('image/jpeg,image/png,image/webp',upload),paste,width),img)
  update()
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
list().catch(e=>app.replaceChildren(e.message))
