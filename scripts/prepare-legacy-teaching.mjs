import assert from 'node:assert/strict'
import fs from 'node:fs'
import {legacy} from '../teach/board.js'
const data=JSON.parse(fs.readFileSync(0,'utf8'))
let warnings=[]
for(const article of data.articles){
  let i=0
  for(const block of article.blocks)for(const b of Object.values(block.boards)){
    b.game=legacy(b.original)
    i++
    assert.equal(b.game.board.length,225)
    assert(b.game.currentPath.reduce((n,j)=>n.children[j],b.game.root))
    if(b.game.warning)warnings.push({url:article.url,board:i,reason:b.game.warning})
  }
  assert.equal(i,article.counts.boards??0)
}
assert.equal(warnings.length,4)
data.warnings=warnings
process.stdout.write(JSON.stringify(data))
