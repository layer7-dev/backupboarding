import { Controller } from '@hotwired/stimulus';

/*
 * Schlägt beim Tippen der Firma automatisch ein Kürzel vor.
 * Sobald das Kürzel von Hand geändert wird, bleibt es unangetastet.
 * Gleiche Regeln wie src/Service/KuerzelGenerator.php.
 */
const RECHTSFORMEN = new Set([
    'GMBH', 'AG', 'KG', 'OHG', 'GBR', 'UG', 'SE', 'EK', 'EV', 'MBH', 'CO', 'KGAA',
    'SA', 'SARL', 'SAGL', 'SRL', 'SPA', 'LTD', 'LLC', 'INC', 'PLC', 'BV', 'NV',
    'GENOSSENSCHAFT', 'HAFTUNGSBESCHRAENKT', 'UND', 'AND',
]);

export function erzeugeKuerzel(firma) {
    const text = (firma || '').trim().toUpperCase()
        .replace(/Ä/g, 'AE').replace(/Ö/g, 'OE').replace(/Ü/g, 'UE').replace(/ß|ẞ/g, 'SS')
        .normalize('NFD').replace(/[̀-ͯ]/g, '');
    const woerter = text.split(/[^A-Z0-9]+/).filter((w) => w && !RECHTSFORMEN.has(w));
    if (woerter.length === 0) return '';
    if (woerter.length === 1) return woerter[0].slice(0, 4);
    let kuerzel = woerter.map((w) => w[0]).join('');
    // Zwei Wörter: auf 3 Zeichen auffüllen (nächster Buchstabe des letzten, sonst des ersten Worts)
    if (kuerzel.length === 2) kuerzel += woerter[1][1] || woerter[0][1] || '';
    return kuerzel.slice(0, 4);
}

export default class extends Controller {
    static targets = ['firma', 'kuerzel'];

    connect() {
        // Von Hand gesetzt, wenn das aktuelle Kürzel nicht dem automatischen Vorschlag entspricht
        this.manuell = this.kuerzelTarget.value !== '' && this.kuerzelTarget.value !== erzeugeKuerzel(this.firmaTarget.value);
    }

    firmaGeaendert() {
        if (!this.manuell) this.kuerzelTarget.value = erzeugeKuerzel(this.firmaTarget.value);
    }

    kuerzelGeaendert() {
        this.kuerzelTarget.value = this.kuerzelTarget.value.toUpperCase();
        this.manuell = this.kuerzelTarget.value !== '';
    }
}
