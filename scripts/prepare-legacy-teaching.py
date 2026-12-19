"""Read the legacy catalog and HTML without changing the existing pages."""
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import sys
from urllib.parse import quote, unquote, urljoin, urlsplit
import uuid

from lxml import etree, html

SITE = 'https://www.renju.org.tw'
SAFE = set('p br strong b em i u s a ul ol li h2 h3 h4 blockquote div span font hr img table thead tbody tfoot tr td th caption'.split())
DROP = {'script','style','iframe','object','embed','form','input','button','svg','math'}
assets = {}

def read(path):
    return html.fromstring(Path(path).read_text(encoding='utf-8-sig'), parser=html.HTMLParser(remove_comments=True, no_network=True))

def norm(s):
    return re.sub(r'\s+', '', s)

def append_text(node, text):
    if text:
        if len(node):
            node[-1].tail = (node[-1].tail or '') + text
        else:
            node.text = (node.text or '') + text

def url(page, target, image=False):
    if not target:
        return None
    resolved = urlsplit(urljoin(SITE+page, target))
    if image:
        assert resolved.netloc == 'www.renju.org.tw' and not (resolved.query or resolved.fragment), target
        path = Path(unquote(resolved.path).lstrip('/'))
        assert path.is_file() and path.resolve().is_relative_to(Path.cwd()), path
        if path not in assets:
            raw = path.read_bytes()
            idx = len(assets)+1
            assets[path] = {'id':idx,'path':str(path),'sha256':hashlib.sha256(raw).hexdigest()}
        return '/__legacy-teach-image__/'+str(assets[path]['id'])
    if resolved.scheme not in ('http','https','mailto','tel'):
        return None
    if resolved.netloc == 'www.renju.org.tw':
        return quote(resolved.path, safe='/:%') + ('?'+resolved.query if resolved.query else '') + ('#'+resolved.fragment if resolved.fragment else '')
    return resolved.geturl()

def compact(node):
    serialized = etree.tostring(node,encoding='unicode',method='html',with_tail=False)
    return serialized[5:-6]

def generate(a, group):
    page = '/'+a.get('href')
    doc = read(page.lstrip('/'))
    body = doc.find('body')
    main = body.find('h1')
    name = ' '.join(a.text_content().split())
    heading = ' '.join(main.text_content().split())
    counts = Counter()
    blocks, boards, warnings = [], {}, []
    wrapper, title = html.Element('div'), ''
    expected = []
    def flush():
        nonlocal wrapper, title, boards
        content = compact(wrapper)
        if title or norm(wrapper.text_content()) or boards or wrapper.xpath('.//img|.//table|.//hr'):
            blocks.append({'type':'section','title':title,'html':content,'boards':boards})
        wrapper, title, boards = html.Element('div'), '', {}
    def convert(parent, source):
        tag = source.tag
        if tag in DROP:
            return
        move = source.get('move')
        if move:
            assert 'board587' in source.get('class','').split()
            counts['boards']+=1
            key = str(uuid.uuid5(uuid.NAMESPACE_URL, SITE+page+'#board-'+str(counts['boards'])))
            boards[key]={'original':move,'numberOffset':int(source.get('numminus','0')),
                         'numbers':source.get('num')!='0','comments':source.get('comment')!='F','layout':'left','width':400}
            node = html.Element('span',{'data-board':key})
            parent.append(node)
            return
        node = html.Element(tag) if tag in SAFE else parent
        if node is not parent:
            parent.append(node)
        if tag=='img':
            counts['images']+=1
            node.set('src',url(page,source.get('src'),True))
            node.set('alt',(source.get('alt') or '')[:200])
            for k in ('width','height'):
                v=source.get(k,'')
                if re.fullmatch(r'[0-9]{2,4}',v) and (40 if k=='width' else 20)<=int(v)<=2400:
                    node.set(k,v)
        if tag=='table': counts['tables']+=1
        if tag=='a':
            link = url(page, source.get('href'))
            if link: node.set('href',link)
        for key in ('colspan','rowspan'):
            if tag in ('th','td') and re.fullmatch(r'(?:[1-9]|1[0-2])',source.get(key,'')): node.set(key,source.get(key))
        align=source.get('align','').lower()
        if node is not parent and align in ('left','center','right','justify'): node.set('align',align)
        append_text(node,source.text)
        for child in source:
            convert(node,child)
            append_text(node,child.tail)
    if norm(heading)!=norm(name):
        title=heading
        expected.append(heading)
    append_text(wrapper,body.text)
    expected.append(body.text or '')
    for element in list(body):
        if element is main or element.get('id')=='myDiv' or element.tag in DROP:
            pass
        elif element.tag=='h2':
            flush();title=element.text_content().strip();expected.append(element.text_content())
        elif element.tag=='div' and 'clear' in element.get('style','') and not element.text_content().strip() and not element.xpath('.//img|.//*[@move]'):
            flush()
        else:
            expected.append(element.text_content())
            convert(wrapper,element)
        append_text(wrapper,element.tail)
        expected.append(element.tail or '')
    flush()
    compare=''.join(b['title']+html.fragment_fromstring(b['html'],create_parent='div').text_content() for b in blocks)
    assert norm(compare)==norm(''.join(expected)), f'{page}: text mismatch'
    original = [len(body.xpath(x)) for x in ('.//*[@move]','.//img','.//table')]
    assert original==[counts[k] for k in ('boards','images','tables')], f'{page}: asset mismatch'
    return {'url':page,'title':name,'category':group,'blocks':blocks,'counts':dict(counts)}

index = read('teach.htm')
docs = []
for child in index.find('body'):
    if child.tag=='h2':
        category=child.text_content().strip()
    if child.tag=='a' and re.fullmatch(r'teach/teach\d{3}\.htm',child.get('href','')):
        docs.append(generate(child,category))
assert len(docs)==len({d['url'] for d in docs})==32
assert len(assets)==111
totals=Counter()
for article in docs: totals.update(article['counts'])
assert totals=={'boards':172,'images':112,'tables':11}
json.dump({'articles':docs,'images':list(assets.values()),'counts':dict(totals)},sys.stdout,ensure_ascii=False,separators=(',',':'))
