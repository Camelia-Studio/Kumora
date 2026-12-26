/*
 * Point d'entrée JavaScript de la vitrine : accueil, connexion, mot de passe oublié, erreurs.
 *
 * Inclus via importmap('app') dans base.html.twig. Sans Stimulus : du JavaScript simple.
 */
import './styles/app.css';
import './styles/vitrine.css';
// Les champs et les messages des formulaires publics sont ceux des pages internes.
import './styles/backoffice.css';
import './styles/theme.css';
import './controllers/csrf_protection_controller.js';
import './theme.js';
import './mobile_menu.js';
