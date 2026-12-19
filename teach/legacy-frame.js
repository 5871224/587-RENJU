(function(){
  const board=document.querySelector('.board587')
  window.jQuery?.(()=>board?.querySelectorAll('textarea[oninput]').forEach(field=>field.removeAttribute('oninput')))
  if(!board)return
  const replyTo=new URL(document.baseURI).origin
  const report=()=>window.parent.postMessage({lessonBoardHeight:Math.ceil(board.getBoundingClientRect().height)},replyTo)
  const observer=new ResizeObserver(report)
  observer.observe(board)
})()
