import { Controller } from "@hotwired/stimulus"

export default class extends Controller {
    static values = {
        files: Array
    }

    confirmDelete() {
        const fileNames = this.filesValue.map(path => path.split('/').pop());
        // La modale affiche son message en HTML : un nom de fichier doit y rester du texte
        const escape = text => text.replaceAll('&', '&amp;').replaceAll('<', '&lt;');
        const fileList = fileNames.map(name => `• ${escape(name)}`).join('<br>');
        const message = `Voulez-vous vraiment supprimer ces ${this.filesValue.length} élément(s) ?<br><br><strong>Fichiers à supprimer :</strong><br>${fileList}`;

        customConfirm(message, 'Suppression en masse').then(confirmed => {
            if (confirmed) {
                this.element.submit();
            }
        });
    }
}
