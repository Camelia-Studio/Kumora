import { Controller } from "@hotwired/stimulus"

const ICONS = {
    success: 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z',
    error: 'M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z',
    warning: 'M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.732-.833-2.5 0L4.732 16.5c-.77.833.192 2.5 1.732 2.5z',
    info: 'M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
}

/*
 * Modales de confirmation et de notification (templates/partials/modals.html.twig).
 * Elles s'ouvrent avec customConfirm() et customAlert(), définies plus bas.
 */
export default class extends Controller {
    static targets = ["title", "message", "icon"]

    show({ detail: { title, message, type = 'success' } }) {
        this.titleTarget.textContent = title
        // Le message peut contenir du HTML : l'appelant échappe ce qui vient de l'utilisateur
        this.messageTarget.innerHTML = message

        if (this.hasIconTarget) {
            this.iconTarget.className = `bo-modal-icon bo-modal-icon-${type}`
            this.iconTarget.querySelector('path').setAttribute('d', ICONS[type] ?? ICONS.info)
        }

        this.previousFocus = document.activeElement
        this.element.classList.remove('hidden')
        document.body.style.overflow = 'hidden'
        this.element.querySelector('button').focus()
    }

    confirm() {
        this.hide(true)
    }

    close() {
        this.hide(false)
    }

    // Clic sur le fond, hors de la modale
    closeOnBackdrop(event) {
        if (event.target === this.element) {
            this.close()
        }
    }

    hide(confirmed) {
        this.element.classList.add('hidden')
        document.body.style.overflow = ''
        this.previousFocus?.focus()

        this.element._resolvePromise?.(confirmed)
        this.element._resolvePromise = null
    }
}

window.customConfirm = function(message, title = 'Confirmer l\'action') {
    const modal = document.getElementById('confirmationModal')

    if (!modal) {
        console.error('confirmationModal not found!')
        return Promise.resolve(false)
    }

    return new Promise((resolve) => {
        modal._resolvePromise = resolve
        modal.dispatchEvent(new CustomEvent('modal:show', { detail: { title, message } }))
    })
}

// Envoie le formulaire du bouton, à l'adresse de son formaction, une fois l'action confirmée
window.confirmSubmit = function(button, message, title) {
    customConfirm(message, title).then(confirmed => {
        if (confirmed) {
            button.form.requestSubmit(button)
        }
    })
}

window.customAlert =function(message, title = 'Notification', type = 'success') {
    const modal = document.getElementById('notificationModal')

    if (!modal) {
        console.error('notificationModal not found!')
        return Promise.resolve()
    }

    modal.dispatchEvent(new CustomEvent('modal:show', { detail: { title, message, type } }))

    return Promise.resolve()
}
