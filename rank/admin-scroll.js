/* Keep the same viewport when an admin list is rebuilt. The browser clamps to the new document bounds. */
window.RankAdminScroll = {
    capture: () => ({left:window.scrollX,top:window.scrollY}),
    restore(position) {
        if (position) window.scrollTo({...position,behavior:'instant'});
    },
    update(render) {
        const position = this.capture();
        render();
        this.restore(position);
    }
};
