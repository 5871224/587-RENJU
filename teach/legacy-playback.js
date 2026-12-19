import {legacy,mountBoard} from './board.js?v=20261219import'

const frames=new WeakMap()
window.addEventListener('message',e=>{
  const frame=e.origin==='null'&&e.source&&frames.get(e.source)
  const height=e.data?.lessonBoardHeight
  if(frame?.isConnected&&Number.isInteger(height)&&height>=1&&height<=16000){
    frame.style.height=height+'px'
  }
})

export function useLegacyPlayback(board){
  if(typeof board.original!=='string'||!board.original||!board.game)return false
  // An edited game must not silently revert to the original moves or position.
  try{return JSON.stringify(legacy(board.original))===JSON.stringify(board.game)}
  catch{return false}
}

export function mountPlayback(host,board){
  if(!useLegacyPlayback(board)){mountBoard(host,board);return}
  const origin=location.origin
  const legacyBoard=document.createElement('div')
  legacyBoard.className='board587'
  legacyBoard.setAttribute('move',board.original)
  legacyBoard.setAttribute('heading','F')
  legacyBoard.setAttribute('comment',board.comments===false?'F':'T')
  legacyBoard.setAttribute('num',board.numbers===false?'0':'1')
  legacyBoard.setAttribute('numhide',String(Number(board.hide)||0))
  legacyBoard.setAttribute('numminus',String(Number(board.numberOffset)||0))
  if(board.controls===false)legacyBoard.classList.add('hide-controls')

  // bb55.js predates the lesson editor. Keep its global selectors and legacy
  // markup inside a sandbox with no same-origin data access or inline scripts.
  const frame=document.createElement('iframe')
  frame.title='舊版五子棋棋盤'
  frame.className='lesson-legacy-frame'
  frame.setAttribute('sandbox','allow-scripts')
  frame.style.cssText='display:block;border:0;width:100%;height:auto;aspect-ratio:1'
  frame.referrerPolicy='no-referrer'
  frame.srcdoc='<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8">'+
    '<meta name="viewport" content="width=device-width,initial-scale=1">'+
    '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; base-uri \'none\'; '+
    'script-src '+origin+'/js/jquery-3.7.1.min.js '+origin+'/bb/bb55.js '+origin+'/bb/html-to-image.min.js '+origin+'/teach/legacy-frame.js; '+
    'style-src \'unsafe-inline\' '+origin+'/bb/bb.css '+origin+'/teach/legacy-frame.css; img-src data: '+origin+'/bb/svg/">'+
    '<link rel="stylesheet" href="'+origin+'/bb/bb.css">'+
    '<link rel="stylesheet" href="'+origin+'/teach/legacy-frame.css?v=1">'+
    '<script defer src="'+origin+'/js/jquery-3.7.1.min.js"></script>'+
    '<script defer src="'+origin+'/bb/bb55.js"></script>'+
    '<script defer src="'+origin+'/teach/legacy-frame.js?v=1"></script>'+
    '</head><body>'+legacyBoard.outerHTML+'</body></html>'
  host.replaceChildren(frame)
  frames.set(frame.contentWindow,frame)
}
