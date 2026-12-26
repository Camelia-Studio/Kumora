import { Controller } from "@hotwired/stimulus"

/*
 * Propose les dossiers de destination sous un champ texte, avec le <datalist> du
 * navigateur : il filtre la liste lui-même et laisse saisir un chemin nouveau.
 */
export default class extends Controller {
    static values = { url: String }

    async connect() {
        const response = await fetch(this.urlValue)
        if (!response.ok) {
            return
        }

        const list = document.createElement('datalist')
        list.id = `${this.element.id}_suggestions`
        list.append(...(await response.json()).map((path) => new Option(path, path)))
        this.element.after(list)
        this.element.setAttribute('list', list.id)
    }
}
