import { Controller } from '@hotwired/stimulus';

/* Berechnet live die Lizenzpunkte aus Edition und Anzahl Workloads */
export default class extends Controller {
    static targets = ['edition', 'anzahl', 'anzahlAnzeige', 'proInstanz', 'summe', 'total', 'workloads'];
    static values = { editionen: Object };

    connect() {
        this.berechne();
    }

    berechne() {
        const punkte = this.editionenValue[this.editionTarget.value] || null;
        let total = 0;
        let workloads = 0;

        this.anzahlTargets.forEach((feld) => {
            const typ = feld.dataset.typ;
            const anzahl = Math.max(0, parseInt(feld.value, 10) || 0);
            const pro = punkte ? punkte[typ] : null;
            workloads += anzahl;
            const anzahlEl = this.anzahlAnzeigeTargets.find((el) => el.dataset.typ === typ);
            if (anzahlEl) anzahlEl.textContent = anzahl;
            total += pro ? anzahl * pro : 0;

            const proEl = this.proInstanzTargets.find((el) => el.dataset.typ === typ);
            const summeEl = this.summeTargets.find((el) => el.dataset.typ === typ);
            if (proEl) proEl.textContent = pro ?? '–';
            if (summeEl) summeEl.textContent = pro ? anzahl * pro : '–';
        });

        this.workloadsTarget.textContent = workloads;
        this.totalTarget.textContent = punkte ? total : '–';
    }
}
