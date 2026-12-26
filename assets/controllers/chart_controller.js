import { Controller } from "@hotwired/stimulus"
import { Chart, registerables } from "chart.js"

Chart.register(...registerables)

// Une couleur par type d'action, lisible sur les deux thèmes de la charte
const PALETTE = [
    'rgb(196, 22, 73)',   // rose
    'rgb(212, 161, 63)',  // or
    'rgb(74, 133, 119)',  // feuille
    'rgb(233, 120, 150)', // rose clair
    'rgb(125, 143, 179)', // bleu gris
    'rgb(181, 101, 29)',  // cuivre
    'rgb(156, 123, 176)', // mauve
    'rgb(140, 106, 90)',  // brun
    'rgb(163, 160, 155)', // gris chaud
]

const DATASET_STYLES = {
    pie: { backgroundColor: PALETTE },
    line: { borderColor: 'rgb(214, 40, 86)', backgroundColor: 'rgba(214, 40, 86, 0.12)', fill: true },
    bar: { backgroundColor: 'rgb(74, 133, 119)' },
}

/*
 * Dessine un graphique Chart.js dans le canvas qui porte ce contrôleur. Chart.js ne
 * suit pas les jetons CSS de la charte : les couleurs du thème courant sont relues à
 * chaque changement de thème.
 *
 * Chargé, comme Chart.js, seulement sur les pages qui ont des graphiques.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { type: String, label: String, labels: Array, data: Array }

    connect() {
        this.draw = this.draw.bind(this)
        this.observer = new MutationObserver(this.draw)
        this.observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
        this.draw()
    }

    disconnect() {
        this.observer.disconnect()
        this.chart.destroy()
    }

    draw() {
        // Sans animation quand on ne fait que changer de thème
        const redraw = this.chart !== undefined
        this.chart?.destroy()

        const styles = getComputedStyle(document.documentElement)
        const token = (name) => styles.getPropertyValue(name).trim()
        const isPie = this.typeValue === 'pie'
        const axis = { ticks: { color: token('--muted') }, grid: { color: token('--line') } }

        this.chart = new Chart(this.element, {
            type: this.typeValue,
            data: {
                labels: this.labelsValue,
                datasets: [{
                    label: this.labelValue,
                    data: this.dataValue,
                    ...DATASET_STYLES[this.typeValue],
                    ...(isPie ? { borderColor: token('--surface') } : {}),
                }],
            },
            options: {
                maintainAspectRatio: false,
                animation: redraw ? false : undefined,
                color: token('--muted'),
                font: { family: getComputedStyle(document.body).fontFamily },
                plugins: isPie ? { legend: { position: 'bottom', labels: { padding: 20, usePointStyle: true } } } : {},
                scales: isPie ? {} : { x: axis, y: { ...axis, beginAtZero: true } },
            },
        })
    }
}
