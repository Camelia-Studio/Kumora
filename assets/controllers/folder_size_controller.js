import { Controller } from "@hotwired/stimulus"

export default class extends Controller {
    static values = {
        path: String,
        calculateUrl: String
    }

    connect() {
        // Charger la taille du dossier en asynchrone
        this.loadSize()
    }

    async loadSize() {
        try {
            // Afficher un spinner pendant le chargement
            this.element.innerHTML = '<span class="bo-spinner bo-spinner-small"></span>'

            const response = await fetch(`${this.calculateUrlValue}?path=${encodeURIComponent(this.pathValue)}`)
            const data = await response.json()

            if (data.success) {
                // Formater la taille
                const formattedSize = this.formatSize(data.size)
                this.element.textContent = formattedSize
            } else {
                this.element.textContent = '-'
            }
        } catch (error) {
            console.error('Error calculating folder size:', error)
            this.element.textContent = '-'
        }
    }

    formatSize(bytes) {
        if (bytes < 0) return '-'

        const sizes = ['B', 'KB', 'MB', 'GB', 'TB']
        const factor = Math.floor((bytes.toString().length - 1) / 3)

        return (bytes / Math.pow(1024, factor)).toFixed(1) + ' ' + sizes[factor]
    }
}
