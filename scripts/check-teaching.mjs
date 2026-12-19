// Run with Node.js 22+ from repository root.
import assert from 'node:assert/strict'
import fs from 'node:fs'
import {legacy} from '../teach/board.js'
const tree=legacy('1!1HH!3HI!0GI!5JG^AAA|12%u597D!0JJ')
assert.deepEqual(tree.currentPath,[0,1])
assert.equal(tree.root.children[0].children[1].text,'好')
assert.equal(tree.root.children[0].children[1].marks[0].text,'A')
assert.equal(legacy('1!100!4HH').root.children[0].children[0].stone,2)
assert.throws(()=>legacy('1!0ZZ'))
let count=0,warnings=0
for(const [,path] of fs.readFileSync('teach.htm','utf8').matchAll(/href="(teach\/teach\d+.htm)"/gi)){
  for(const [,moves] of fs.readFileSync(path,'utf8').matchAll(/\bmove=['"]([^"']+)['"]/gi)){
    const game=legacy(moves)
    if(game.warning){warnings++;console.warn(path,count+1,game.warning)}
    assert.ok(game.currentPath.reduce((n,i)=>n.children[i],game.root))
    count++
  }
}
assert.ok(count>0)
console.log({count,warnings})
