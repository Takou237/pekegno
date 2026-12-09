/**
 * Production du 09/12 : tant que le catalogue n'est pas prêt, le site public
 * ne montre QUE la vérification des certificats (recherche + page ouverte par
 * le QR code). Activé au build : VITE_CERTIFICATES_ONLY=true (deploy/build.sh prod).
 * Rebuild sans l'option pour ouvrir le site complet, sans changer le code.
 */
export const CERTIFICATES_ONLY = import.meta.env.VITE_CERTIFICATES_ONLY === 'true';
