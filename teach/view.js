import {sanitizeBriefEditorHtml} from '/Sched/assets/block-editor-v1.js?v=20261219b'
import {mountBoard} from './board.js'

export const app=document.querySelector('#lesson')
export function el(tag,cls='',text=''){
  const e=document.createElement(tag)
  e.className=cls;e.textContent=text
  return e
}
export function link(label,id){
  const a=el('a','',label)
  a.href='/teach/catalog.php'+(id?'?id='+Number(id):'')
  return a
}
export function rich(html){
  const e=el('div','rich')
  e.innerHTML=sanitizeBriefEditorHtml(html||'',true)
  return e
}
export function videoID(url){
  return String(url||'').match(/^(?:https?:\/\/)?(?:(?:www\.|m\.)?youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([\w-]{11})(?:[?&#/]|$)/)?.[1]
}
export function catalog(data){
  app.replaceChildren(el('h1','','教學'))
  if(!data.items.length)app.append(el('p','','新版尚無公開教學。'),Object.assign(el('a','','閱讀原教學'),{href:'/teach.htm'}))
  for(const c of data.cats){
    const group=el('section','topic')
    group.append(el('h2','',c.name))
    for(const s of [null,...data.series.filter(v=>v.category==c.id)]){
      const articles=data.items.filter(a=>a.category==c.id&&a.series==(s?.id??null))
      if(!articles.length)continue
      const row=el('div','course')
      if(s)row.append(el('strong','',s.name))
      articles.forEach((a,i)=>{
        if(i)row.append(el('span','',s?'→':'．'))
        row.append(link(a.title,a.id))
      })
      group.append(row)
    }
    app.append(group)
  }
}
const lazy=new IntersectionObserver(entries=>{
  for(const {target,isIntersecting} of entries)if(isIntersecting){
    lazy.unobserve(target)
    target.load()
  }
},{rootMargin:'400px'})
export function article(doc,data){
  lazy.disconnect()
  const root=el('article','reading')
  root.append(el('h1','',doc.title||'未命名教學'))
  for(const b of doc.blocks){
    const section=el('section','part')
    if(b.type==='section'){
      if(b.title)section.append(el('h2','',b.title))
      const body=rich(b.html)
      if(data)for(const img of body.querySelectorAll('img')){
        const id=img.getAttribute('src')?.match(/^\/rank\/teaching\.php\?image=(\d+)$/)?.[1]
        if(id)img.src='catalog.php?article='+Number(doc.id)+'&image='+id
      }
      for(const slot of body.querySelectorAll('[data-board]')){
        const board=b.boards?.[slot.dataset.board]
        if(!board)continue
        const box=el('span','board '+(board.layout||'left'))
        box.style.maxWidth=(Number(board.width)||430)+'px'
        box.load=()=>mountBoard(box,board)
        slot.replaceWith(box)
        lazy.observe(box)
      }
      section.append(body)
    }else if(b.type==='heading')section.append(el('h2','',b.title))
    else if(b.type==='line')section.append(el('hr'))
    else if(b.type==='fold'){
      const box=el('details')
      box.append(el('summary','',b.title||'顯示解答'),rich(b.html));section.append(box)
    }else if(b.type==='image'&&b.image){
      const img=el('img')
      img.loading='lazy';img.alt=b.title||''
      img.src=(data?'catalog.php?article='+Number(doc.id)+'&':'/rank/teaching.php?')+'image='+Number(b.image)
      img.style.width=(Number(b.width)||100)+'%'
      section.append(img,el('figcaption','',b.title))
    }else if(b.type==='video'&&videoID(b.url)){
      const frame=el('iframe')
      frame.src='https://www.youtube-nocookie.com/embed/'+videoID(b.url)
      frame.loading='lazy';frame.title='教學影片';frame.allowFullscreen=true;section.append(frame)
    }else if(b.type==='board'){
      section.classList.add('diagram',b.layout||'left')
      const board=el('div','board')
      board.style.maxWidth=(Number(b.width)||430)+'px'
      board.load=()=>mountBoard(board,b)
      section.append(board,rich(b.html));lazy.observe(board)
    }else section.append(rich(b.html))
    root.append(section)
  }
  if(data){
    const series=doc.series?data.items.filter(x=>x.series==doc.series):[]
    const i=series.findIndex(x=>x.id==doc.id)
    const nav=el('nav','course')
    if(i>0)nav.append(link('← '+series[i-1].title,series[i-1].id))
    nav.append(link('教學目錄'))
    if(i>=0&&series[i+1])nav.append(link(series[i+1].title+' →',series[i+1].id))
    root.append(nav)
  }
  return root
}
