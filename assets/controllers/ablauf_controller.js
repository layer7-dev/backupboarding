import { Controller } from '@hotwired/stimulus';

/*
 * Arbeitet die Onboarding-Schritte nacheinander ab (von oben nach unten).
 * Jeder Schritt wird per POST ausgeführt; der Status wechselt "offen" → "läuft" → grüner Haken.
 * Damit man den Ablauf verfolgen kann, dauert jeder Schritt mindestens `mindauer` Millisekunden.
 */
export default class extends Controller {
    static targets = ['schritt', 'ende', 'meldung', 'ok', 'zurueck', 'zugang', 'nacharbeit'];
    static values = { url: String, token: String, mindauer: { type: Number, default: 1000 } };

    connect() {
        if (this.laeuft) return;
        this.laeuft = true;
        this.starte();
    }

    async starte() {
        let fehler = null;
        const warnungen = [];

        for (const li of this.schrittTargets) {
            const schritt = li.dataset.schritt;
            this.zeige(li, { zustand: 'laeuft' });

            const [ergebnis] = await Promise.all([this.fuehreAus(schritt), this.warte(this.mindauerValue)]);
            this.zeige(li, ergebnis);

            if (ergebnis.zugangsdaten) this.zeigeZugang(ergebnis.zugangsdaten);
            if (ergebnis.nacharbeit) this.zeigeNacharbeit(ergebnis.nacharbeit);
            if (ergebnis.warnung) warnungen.push(ergebnis.warnung);
            if (ergebnis.zustand !== 'erledigt') {
                fehler = ergebnis.meldung || 'Unbekannter Fehler';
                break;
            }
        }

        this.beende(fehler, warnungen);
    }

    async fuehreAus(schritt) {
        try {
            const antwort = await fetch(this.urlValue.replace('__SCHRITT__', schritt), {
                method: 'POST',
                headers: { 'X-CSRF-Token': this.tokenValue, Accept: 'application/json' },
            });
            return await antwort.json();
        } catch (e) {
            return { zustand: 'fehler', meldung: `Keine Antwort vom Server (${e.message})` };
        }
    }

    zeige(li, { zustand, demo, probe, meldung, hinweis }) {
        const status = li.querySelector('[data-rolle="status"]');
        const infoEl = li.querySelector('[data-rolle="info"]');
        const badge = (klasse, text, titel) => {
            const span = document.createElement('span');
            span.className = `step-state ${klasse}`;
            span.textContent = text;
            if (titel) span.title = span.ariaLabel = titel;
            return span;
        };

        li.classList.toggle('is-running', zustand === 'laeuft');
        if (zustand === 'laeuft') {
            status.replaceChildren(badge('step-running', 'läuft …'));
        } else if (zustand === 'erledigt') {
            status.replaceChildren(
                badge('step-done', '✓', 'erledigt'),
                ...(demo ? [badge('step-demo', 'Demo')] : []),
                ...(probe ? [badge('step-probe', 'Probe', 'Nichts gesendet – Schreibschalter ist aus')] : []),
            );
        } else if (zustand === 'fehler') {
            status.replaceChildren(badge('step-error', 'Fehler'));
        }

        // Unter dem Schritt steht eine Fehlermeldung oder ein Hinweis (z. B. was die Probe gesendet hätte)
        const fehler = zustand === 'fehler';
        const text = fehler ? (meldung || 'Unbekannter Fehler') : (zustand === 'erledigt' ? hinweis || '' : '');
        infoEl.textContent = text;
        infoEl.hidden = !text;
        infoEl.classList.toggle('step-info-error', fehler);
        infoEl.classList.toggle('step-hinweis', !fehler && !!text);
    }

    // Bereich "Noch von Hand zu erledigen" (Offboarding), z. B. Pulse-Company deaktivieren
    zeigeNacharbeit(daten) {
        if (!this.hasNacharbeitTarget) return;
        for (const [feld, wert] of Object.entries(daten)) {
            for (const el of this.nacharbeitTarget.querySelectorAll(`[data-feld="${feld}"]`)) el.textContent = wert;
        }
        this.nacharbeitTarget.hidden = false;
    }

    zeigeZugang(daten) {
        for (const [feld, wert] of Object.entries(daten)) {
            const el = this.zugangTarget.querySelector(`[data-feld="${feld}"]`);
            if (el) el.textContent = wert;
        }
        // Abschnitte (z. B. VSPC-Zugang) erst zeigen, wenn eines ihrer Felder gefüllt ist
        for (const gruppe of this.zugangTarget.querySelectorAll('[data-gruppe]')) {
            gruppe.hidden = ![...gruppe.querySelectorAll('[data-feld]')].some((el) => el.textContent !== '');
        }
        this.zugangTarget.hidden = false;
    }

    beende(fehler, warnungen) {
        this.meldungTarget.className = `flash ${fehler ? 'flash-error' : 'flash-ok'}`;
        this.meldungTarget.textContent = fehler
            ? `Abgebrochen: ${fehler}`
            : ['Alle Schritte erfolgreich durchgelaufen.', ...warnungen].join(' ');
        this.okTarget.hidden = !!fehler;
        this.zurueckTarget.hidden = !fehler;
        this.endeTarget.hidden = false;
    }

    warte(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }
}
