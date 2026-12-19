const point=s=>s==='00'?-1:s.charCodeAt(0)-65+15*(s.charCodeAt(1)-65)
const label=i=>i<0?'停一手':String.fromCharCode(65+i%15)+(1+Math.floor(i/15))
const node=(move=-1,stone=0)=>({move,stone,children:[],marks:[],text:''})
export const emptyBoard=()=>({width:15,height:15,mode:'record',board:Array(225).fill(0),root:node(),nextSide:1,currentPath:[]})

// board587 stores a depth-first tree. Bit 1 saves a sibling, bit 0 continues down.
export function legacy(value){
  const d=emptyBoard(), stack=[]
  const tokens=value.trim().split('!')
  let n=d.root,path=[],side=1,ended=false
  for(let i=0;i<tokens.length;i++){
    const [head,marks]=tokens[i].split('^')
    if(/^[A-O]{2}$/.test(head) && (ended||tokens[i+1]?.slice(1,3)===head)){ d.warning='已略過多餘的舊座標，請核對變化';continue }
    if(ended&&head[0]==='2'&&tokens[i-1]==='0'+head.slice(1)&&n.move===point(head.slice(1,3))){ d.warning='舊棋譜有重複終點，請核對後續變化';ended=false;continue }
    if(ended||!(/^[0-7]/.test(head)))throw Error('棋譜格式錯誤，第 '+i+' 筆')
    const flag=Number(head[0])
    if(i){
      const xy=head.slice(1,3)
      if(!/^(00|[A-O]{2})$/.test(xy))throw Error('落點超出棋盤')
      if(flag&2)stack.push([n,path,side])
      path=[...path,n.children.length]
      const child=node(point(xy),side)
      n.children.push(child)
      n=child
      side=3-side
    }else d.title=unescape(head.slice(1))
    if(flag&4)d.currentPath=path
    for(const m of (marks||'').split('|')){
      const xy=m.slice(0,2),text=unescape(m.slice(2))
      if(xy==='12')n.text=text
      else if(/^[A-O]{2}$/.test(xy)&&text)n.marks.push({type:'text',color:0,x:point(xy)%15,y:Math.floor(point(xy)/15),text})
    }
    if(!(flag&1)){
      if(stack.length)[n,path,side]=stack.pop()
      else ended=true
    }
  }
  return d
}
export async function readGame(file){
  if(file.size>6000000)throw Error('檔案過大，請先擷取需要的變化')
  await import('/BD1/rapfi/5db-format.js')
  const buffer=new Uint8Array(await file.arrayBuffer())
  let game
  if(/\.lib$/i.test(file.name)){
    await import('/BD1/rapfi/vcf-legacy-record-formats.js')
    game=window.VCFLegacyRecordFormats.decode(buffer,'lib')
  }else game=window.FiveDB.decode(buffer)
  if(game.width!==15||game.height!==15)throw Error('目前支援 15 路棋盤')
  game.board=Array.from(game.board)
  return game
}
function transform(d,mode){
  function map(i){
    if(i<0)return i
    const x=i%15,y=Math.floor(i/15)
    return mode==='旋轉'?14-y+x*15:mode==='左右翻轉'?14-x+y*15:x+(14-y)*15
  }
  const original=d.board.slice()
  original.forEach((v,i)=>d.board[map(i)]=v)
  function visit(n){
    n.move=map(n.move??-1)
    for(const m of n.marks||[]){
      for(const prefix of ('tx' in m?['','t']:[''])){
        const i=map(m[prefix+'x']+15*m[prefix+'y'])
        m[prefix+'x']=i%15
        m[prefix+'y']=Math.floor(i/15)
      }
    }
    n.children.forEach(visit)
  }
  visit(d.root)
}
export function mountBoard(host,b,change){
  const d=b.game
  let path=d.currentPath.slice(),mode='交替',mark='A'
  const canvas=document.createElement('canvas')
  canvas.width=canvas.height=960
  canvas.setAttribute('aria-label','五子棋棋盤')
  const ctx=canvas.getContext('2d')
  const tools=document.createElement('div'),nav=document.createElement('div')
  const notes=document.createElement(change?'textarea':'div')
  notes.placeholder='本手解說'
  tools.className=nav.className='bar'
  host.replaceChildren(canvas,nav,notes,tools)
  const chain=()=>path.reduce((a,i)=>[...a,a.at(-1).children[i]],[d.root])
  const current=()=>chain().at(-1)
  const coord=i=>[60*(i%15+1),60*(Math.floor(i/15)+1)]
  function button(parent,title,fn,disabled=false){
    const el=document.createElement('button')
    el.type='button';el.textContent=title;el.disabled=disabled
    el.onclick=()=>{fn();draw()}
    parent.append(el)
  }
  function write(text,x,y,color,size=30){
    ctx.fillStyle=color;ctx.font='bold '+size+'px Arial';ctx.textAlign='center';ctx.textBaseline='middle'
    ctx.fillText(text,x,y,56)
  }
  function dot(x,y,r,fill,stroke){
    ctx.beginPath();ctx.arc(x,y,r,0,2*Math.PI)
    if(fill){ctx.fillStyle=fill;ctx.fill()}
    if(stroke){ctx.strokeStyle=stroke;ctx.stroke()}
  }
  function line(x,y,u,v,col){
    ctx.beginPath();ctx.moveTo(x,y);ctx.lineTo(u,v);ctx.strokeStyle=col;ctx.stroke()
  }
  function draw(){
    const list=chain(),n=list.at(-1)
    ctx.fillStyle='#edc382';ctx.fillRect(0,0,960,960);ctx.lineWidth=2
    for(let i=0;i<15;i++){
      const t=(i+1)*60
      line(t,60,t,900,'#704c29');line(60,t,900,t,'#704c29')
      write(String.fromCharCode(65+i),t,24,'#644423',26)
      write(i+1,24,t,'#644423',26)
    }
    for(const i of [48,56,112,168,176])dot(...coord(i),7,'#55371e')
    function stone(i,side,num){
      if(i<0||!side)return
      const [x,y]=coord(i)
      dot(x,y,27,side===1?'#202326':'#fffdf8','#563e22')
      const last=num && num===path.length
      if(last){ctx.lineWidth=4;dot(x,y,27,null,'#d33427');ctx.lineWidth=2}
      const shown=num-(Number(b.numberOffset)||0)
      if(shown>0 && b.numbers!==false && num>(b.hide||0))write(shown,x,y,side===1?'white':'#12191d',shown>99?24:32)
    }
    d.board.forEach((s,i)=>stone(i,s))
    list.slice(1).forEach((v,i)=>stone(v.move,v.stone,i+1))
    if(change||n.children.length>1)n.children.forEach(v=>{if(v.move>=0)dot(...coord(v.move),10,'#007678')})
    for(const m of n.marks||[]){
      const [x,y]=coord(m.x+m.y*15)
      ctx.lineWidth=5
      if(m.type==='text'){dot(x,y,23,'#fff4cc');write(m.text,x,y,'#a62620')}
      else if(m.type==='circle')dot(x,y,21,null,'#bb2821')
      else {
        const [u,v]=coord(m.tx+m.ty*15)
        line(x,y,u,v,'#b92721')
        if(m.type==='arrow')for(const a of [-.45,.45]){
          const t=Math.atan2(y-v,x-u)+a
          line(u,v,u+25*Math.cos(t),v+25*Math.sin(t),'#b92721')
        }
      }
    }
    if(change)notes.value=n.text||''
    else notes.textContent=b.comments===false?'':n.text||''
    nav.replaceChildren()
    if(change||b.controls!==false){
      button(nav,'起點',()=>path=[],!path.length)
      button(nav,'上手',()=>path.pop(),!path.length)
      nav.append('第 '+path.length+' 手')
      button(nav,'下手',()=>path.push(0),!n.children.length)
      button(nav,'終點',()=>{while(current().children.length)path.push(0)},!n.children.length)
      button(nav,'復位',()=>path=d.currentPath.slice())
      if(n.children.length>1)n.children.forEach((v,i)=>button(nav,label(v.move),()=>path.push(i)))
    }
  }
  function modified(){
    d.currentPath=path.slice();change();draw()
  }
  canvas.onclick=e=>{
    const r=canvas.getBoundingClientRect(),x=Math.round((e.clientX-r.left)*16/r.width)-1,y=Math.round((e.clientY-r.top)*16/r.height)-1
    if(x<0||x>14||y<0||y>14)return
    const i=x+y*15,n=current(),k=n.children.findIndex(v=>v.move===i)
    if(!change){
      if(b.controls!==false&&k>=0){path.push(k);draw()}
      return
    }
    if(mode==='標記'){
      n.marks??=[]
      const ix=n.marks.findIndex(v=>v.x===x&&v.y===y)
      if(ix>=0)n.marks.splice(ix,1)
      else n.marks.push({x,y,color:0,type:'text',text:mark||'○'})
    }else if(mode==='移除'){
      const at=chain().findIndex(v=>v.move===i)
      if(at>0){
        if(!confirm('移除此手和後續變化？'))return
        path=path.slice(0,at)
        const del=path.pop()
        current().children.splice(del,1)
      }else d.board[i]=0
    }else if(k>=0){path.push(k);draw();return}
    else {
      if(d.board[i]||chain().some(v=>v.move===i))return
      const side=mode==='黑棋'?1:mode==='白棋'?2:n.stone?3-n.stone:d.nextSide
      path.push(n.children.length);n.children.push(node(i,side))
    }
    modified()
  }
  if(change){
    notes.oninput=()=>{current().text=notes.value;change()}
    const select=document.createElement('select')
    for(const name of ['交替','黑棋','白棋','移除','標記'])select.add(new Option(name,name))
    select.onchange=()=>mode=select.value
    const input=document.createElement('input')
    input.size=3;input.maxLength=4;input.value='A';input.title='標記文字，例如 B、△、○'
    input.oninput=()=>{mark=input.value;mode=select.value='標記'}
    tools.append(select,input)
    button(tools,'設為開啟局面',modified)
    for(const m of ['旋轉','左右翻轉','上下翻轉'])button(tools,m,()=>{transform(d,m);change()})
  }
  draw()
  return draw
}
