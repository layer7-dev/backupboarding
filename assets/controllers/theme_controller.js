import { Controller } from '@hotwired/stimulus';

/* Umschalter Hell / Dunkel / System, Auswahl wird im Browser gespeichert */
export default class extends Controller {
    static targets = ['button'];

    connect() {
        let mode = 'system';
        try { mode = localStorage.getItem('theme') || 'system'; } catch (e) {}
        this.apply(mode);
    }

    set(event) {
        const mode = event.params.value;
        try { localStorage.setItem('theme', mode); } catch (e) {}
        this.apply(mode);
    }

    apply(mode) {
        const root = document.documentElement;
        if (mode === 'system') {
            root.removeAttribute('data-theme');
        } else {
            root.setAttribute('data-theme', mode);
        }
        this.buttonTargets.forEach((b) => {
            b.classList.toggle('is-active', b.dataset.themeValueParam === mode);
        });
    }
}
