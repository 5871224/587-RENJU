(async () => {
  'use strict';
  const host = document.getElementById('myDiv') || document.getElementById('tra-menu-host');
  if (!host) return;
  try {
    const response = await fetch('/menu.html', {cache: 'no-cache'});
    if (!response.ok) throw new Error('HTTP ' + response.status);
    const source = new DOMParser().parseFromString(await response.text(), 'text/html');
    const menu = source.querySelector('nav#menu');
    if (!menu) throw new Error('缺少網站導覽');
    const nav = document.importNode(menu, true);
    const groups = Array.from(nav.querySelectorAll('.menu-main > .menu-group'));
    const path = window.location.pathname.toLowerCase();
    let section = 0;
    if (path === '/sched/messages.html') {
      section = 4;
    } else if (path === '/rule.htm' || path === '/open.htm' || path === '/teach.htm' || path.startsWith('/teach/')) {
      section = 1;
    } else if (path.startsWith('/riftw/') || path.startsWith('/game/') || path.startsWith('/sched/')) {
      section = 2;
    } else if (path === '/net.htm' || path === '/test.htm' ||
      path === '/5.php' || path.startsWith('/program/') || path.startsWith('/bb/') ||
      path.startsWith('/ch/') || path.startsWith('/bd/') || path.startsWith('/bd1/')) {
      section = 3;
    }
    groups.forEach((group, index) => group.classList.toggle('is-current', index === section));
    nav.querySelectorAll('.submenu a').forEach(link => {
      const destination = new URL(link.href, window.location.href);
      if (destination.origin === window.location.origin &&
        (destination.pathname.toLowerCase() === path ||
          (path.startsWith('/teach/') && destination.pathname.toLowerCase() === '/teach.htm'))) {
        link.setAttribute('aria-current', 'page');
      }
    });
    host.replaceChildren(nav);
    host.dispatchEvent(new Event('site-menu-ready'));
  } catch (error) {
    console.error('導覽選單載入失敗', error);
    const link = document.createElement('a');
    link.href = '/menu.html';
    link.textContent = '網站導覽';
    if (host.id === 'tra-menu-host') link.style.color = '#f8f7f1';
    host.replaceChildren(link);
  }
})();
