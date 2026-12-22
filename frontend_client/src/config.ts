/**
 * Production du 09/12 : tant que le catalogue n'est pas prêt, le site public
 * ne montre QUE la vérification des certificats (recherche + page ouverte par
 * le QR code). Activé au build : VITE_CERTIFICATES_ONLY=true (deploy/build.sh prod).
 * Rebuild sans l'option pour ouvrir le site complet, sans changer le code.
 */
export const CERTIFICATES_ONLY = import.meta.env.VITE_CERTIFICATES_ONLY === 'true';

/**
 * Mode « espace apprenant » : le portail client sans le catalogue public,
 * le panier ni le paiement. Activé au build : VITE_LEARNER_SPACE_ONLY=true
 * (deploy/build.sh learner). Priorité : CERTIFICATES_ONLY > LEARNER_SPACE_ONLY > complet.
 */
export const LEARNER_SPACE_ONLY = import.meta.env.VITE_LEARNER_SPACE_ONLY === 'true';
