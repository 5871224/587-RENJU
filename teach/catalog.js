import {app,link,catalog,article} from './view.js?v=20261219import'
try{
  const id=Number(new URLSearchParams(location.search).get('id'))||0
  const data=await (await fetch('catalog.php?data=1&id='+id)).json()
  if(data.error)throw Error(data.error)
  if(data.doc){
    document.title=data.doc.title+'｜教學'
    app.replaceChildren(link('← 教學目錄'),article(data.doc,data))
  }else catalog(data)
}catch(e){app.replaceChildren(e.message,' ',link('教學目錄'))}
