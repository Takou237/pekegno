# -*- coding: utf-8 -*-
"""
Génère le cahier de test du 03/12/2026 (HTML -> PDF via Chrome headless).
  python3 doc/recette/cahier_de_test.py      # écrit doc/recette/cahier-de-test-2026-12-03.html
Le PDF est produit à la racine du dépôt (voir la commande en bas du fichier).
"""
import html, os

PWD = "Pekegno@2026"
ADMIN = "http://localhost:5175"
PUBLIC = "http://localhost:5176"

# Comptes créés par `php artisan recette:comptes --apply` (même mot de passe pour tous)
ACC = {
    "SA":  ("michaelkengne7@gmail.com",   "Super-admin",              "Michael Kengne",  "oui"),
    "DG":  ("kengnem070@gmail.com",       "Directeur général",        "Mike Kengne",     "oui"),
    "CAI": ("mikeyken848@gmail.com",      "Caissière",                "Mikey Ken",       "oui"),
    "DIR": ("kengnem070+dir@gmail.com",   "Directeur (pays)",         "Daniel Essomba",  "oui"),
    "CPT": ("mikeyken848+cpt@gmail.com",  "Comptable",                "Carole Ngo Bassa","oui"),
    "CHA": ("michaelkengne7+ca@gmail.com","Chef d'agence",            "Alain Fotso",     "oui"),
    "CHD": ("michaelkengne7+cd@gmail.com","Chef de département Academy","Brigitte Ondoa","oui"),
    "V1":  ("kengnem070+v1@gmail.com",    "Commercial",               "Paul Mbida",      "non"),
    "V2":  ("kengnem070+v2@gmail.com",    "Commercial",               "Sarah Nkeng",     "non"),
    "FOR": ("mikeyken848+f1@gmail.com",   "Formateur",                "Eric Tchinda",    "non"),
    "CM":  ("mikeyken848+cm@gmail.com",   "Community manager",        "Linda Abena",     "non"),
    "CLI": ("michaelkengne7+cl@gmail.com","Cliente (apprenante)",     "Jeanne Mvondo",   "non"),
    "NV":  ("kengnem070+nv@gmail.com",    "Commercial (1re connexion)","Hervé Kamga",    "non"),
}
INBOX = {"michaelkengne7": "michaelkengne7@gmail.com", "kengnem070": "kengnem070@gmail.com", "mikeyken848": "mikeyken848@gmail.com"}

def inbox(key):
    local = ACC[key][0].split("@")[0].split("+")[0]
    return INBOX[local]

def who(key, site="admin"):
    email, role, name, tfa = ACC[key]
    url = PUBLIC if site == "client" else ADMIN
    extra = f" — code 2FA envoyé à <b>{inbox(key)}</b>" if tfa == "oui" else ""
    return (f'<div class="who"><span class="tag">Se connecter</span> {html.escape(role)} — {html.escape(name)}<br>'
            f'<b>{email}</b> / <b>{PWD}</b> sur <a href="{url}">{url.replace("http://","")}</a>{extra}</div>')

def esc(s):
    return s

# Chaque test : (id, titre, points du client, [(compte|None, site, [étapes])...], attendu, note)
SECTIONS = []

def section(title, intro, tests):
    SECTIONS.append((title, intro, tests))

# ---------------------------------------------------------------- A
section("A. Connexion et sécurité", "Mots de passe, double authentification, rôles.", [
 ("A1", "Double authentification obligatoire (2FA)", "P6",
  [("SA","admin",[
    "Ouvrir la page de connexion, saisir l'e-mail et le mot de passe, cliquer <b>Se connecter</b>.",
    "L'écran « Vérification en deux étapes » apparaît : ouvrir la boîte <b>michaelkengne7@gmail.com</b> (regarder aussi les spams), copier le code à 6 chiffres.",
    "Saisir le code → le tableau de bord s'affiche.",
    "Se déconnecter (menu de l'avatar en haut à droite)."]),
   ("V1","admin",[
    "Se connecter avec le commercial : aucun code n'est demandé (la 2FA concerne super-admin, directeur général, directeur, comptable, caissier, chefs d'agence et de département)."])],
  "Le super-admin ne peut pas entrer sans le code reçu par e-mail ; le commercial entre directement.",
  "La 2FA concerne aussi les chefs d'agence et de département (décision du 03/12) : leurs comptes de recette reçoivent un code."),
 ("A2", "Changement du mot de passe de départ imposé", "P3",
  [("NV","admin",[
    "Se connecter avec le compte de Hervé Kamga (compte neuf).",
    "L'application ouvre <b>Profil → Paramètres</b> avec un message demandant de changer le mot de passe.",
    "Essayer de cliquer sur un autre menu (Prospects, Tableau de bord…) : on reste bloqué sur le changement de mot de passe.",
    "Mot de passe actuel : <b>Pekegno@2026</b> ; nouveau : <b>Pekegno@2027</b> (2 fois) → <b>Enregistrer</b>.",
    "Les menus redeviennent accessibles. Se déconnecter et se reconnecter avec <b>Pekegno@2027</b>."])],
  "Aucune page n'est accessible avant le changement ; après, tout fonctionne avec le nouveau mot de passe.",
  "Pour la suite, le mot de passe de Hervé Kamga est <b>Pekegno@2027</b>."),
 ("A3", "Mot de passe oublié (e-mail)", "—",
  [(None,"admin",[
    "Sur la page de connexion, cliquer <b>Mot de passe oublié ?</b>.",
    "Saisir <b>kengnem070+v2@gmail.com</b> → <b>Envoyer le lien de réinitialisation</b>.",
    "Ouvrir la boîte <b>kengnem070@gmail.com</b> : e-mail « Réinitialisation » reçu → cliquer le lien.",
    "Choisir <b>Pekegno@2026</b> comme nouveau mot de passe (on garde le même pour la suite) → se connecter avec."])],
  "L'e-mail arrive, le lien ouvre localhost:5175, la connexion fonctionne.", ""),
 ("A4", "Le directeur général attribue n'importe quel rôle (sauf super-admin)", "P20",
  [("DG","admin",[
    "Menu <b>Paramètres → Utilisateurs</b> (ou <b>Utilisateurs</b>) → <b>Créer un utilisateur</b>.",
    "Prénom <b>Nadia</b>, nom <b>Mballa</b>, e-mail <b>kengnem070+chef2@gmail.com</b>, rôle <b>Chef d'agence</b>, agence : <b>Agence Yaoundé Centre</b> (⚠ pas « Agence Principale Douala » : une agence n'a qu'un seul chef, Alain Fotso serait remplacé et perdrait son rôle) → Enregistrer.",
    "Ouvrir la liste des rôles d'un utilisateur : l'option <b>Super Admin</b> n'est pas proposée au directeur général.",
    "Ouvrir la boîte <b>kengnem070@gmail.com</b> : e-mail de bienvenue avec les identifiants de Nadia Mballa."]),
   (None,"admin",[
    "Se connecter avec <b>kengnem070+chef2@gmail.com</b> et le mot de passe reçu par e-mail : code 2FA (chef d'agence), puis changement de mot de passe imposé (comme A2), puis le menu <b>Mon équipe</b> de son agence apparaît."])],
  "Le rôle chef d'agence s'attribue ; le directeur général ne peut pas créer de super-admin.", ""),
 ("A5", "Chef d'agence : création de comptes et export des clients", "à montrer en direct",
  [("CHA","admin",[
    "Menu de l'agence → <b>Utilisateurs</b> (page Équipes de l'agence) : le bouton de création d'utilisateur est présent.",
    "Menu de l'agence → <b>Clients</b> : le bouton d'export est présent."])],
  "Le chef d'agence peut créer des comptes et exporter la liste des clients (décision de Mike du 03/12).", ""),
 ("A6", "Comptes sans nom de personne (Pekegno, demo, mailinator…)", "P7",
  [(None,"ssh",[
    "Terminal : <code>doc/recette/local.sh artisan security:audit-accounts</code> → liste des comptes suspects (les comptes de démo « admin… », « caissier… » y figurent ; aucun compte de recette ni « Vendeur PEKEGNO »).",
    "<code>doc/recette/local.sh artisan security:audit-accounts --delete</code> → ces comptes disparaissent de <b>Utilisateurs</b> (ceux qui ont des factures sont désactivés au lieu d'être supprimés)."])],
  "La liste ne contient que des comptes génériques ; la suppression les retire de la liste des utilisateurs.", ""),
 ("A7", "Menu d'un compte à sécuriser (tous les rôles)", "correction du 03/12",
  [("CHA","admin",[
    "Se connecter (code 2FA) : le menu de gauche est celui de l'agence (Vue d'ensemble, Départements, Commerciaux…), sur le tableau de bord comme sur <b>Profil → Paramètres</b>."]),
   (None,"ssh",["Terminal (désactive la 2FA d'Alain Fotso) :<pre>docker exec pekegno-recette-pg psql -U pekegno -d pekegno_recette -c \\\n  \"UPDATE users SET two_factor_enabled=false WHERE email='michaelkengne7+ca@gmail.com'\"</pre>"]),
   ("CHA","admin",[
    "Se reconnecter : on arrive sur <b>Profil → Paramètres</b> ; le menu ne contient que <b>« Sécurisez votre compte » → Profil · Sécurité</b> (plus aucun lien qui mènerait à une erreur).",
    "Activer la double authentification par e-mail (code reçu dans la boîte michaelkengne7) → le menu normal de l'agence réapparaît aussitôt, sans recharger la page."])],
  "Même comportement pour tous les rôles : menu réduit tant que la 2FA n'est pas activée ou le mot de passe pas changé (vérifié par Claude pour les 10 rôles du personnel).",
  "Un compte sans rôle (ex. ancien chef remplacé) voit « Aucun rôle attribué : contactez l'administration » et la seule page Profil."),
 ("A8", "Fiche d'un utilisateur : ventes, factures, commissions", "demande du 03/12",
  [("SA","admin",[
    "<b>Paramètres → Utilisateurs</b> : cliquer sur le nom <b>Paul Mbida</b> (fait après les tests B, qui lui créent des ventes).",
    "La fiche s'ouvre : rôle, agence, dernière connexion, puis les compteurs de la période (ventes validées, chiffre d'affaires, encaissé, ventes à valider, commissions).",
    "Tableau <b>Ventes</b> : ses factures de B1/B3 (clic sur un numéro → la facture). Changer la période (« Mois dernier ») → les chiffres suivent.",
    "Ouvrir la fiche de <b>Mikey Ken</b> (caissière) : les ventes qu'elle a saisies pour un autre vendeur sont dans « Factures saisies pour un autre vendeur », pas dans ses ventes."]),
   ("CHA","admin",[
    "<b>Agence → Utilisateurs</b> : la fiche d'un membre de son agence s'ouvre ; celle d'un compte d'une autre agence est refusée."])],
  "Le chef d'agence ne voit que les fiches de son agence ; personne d'autre que le super-admin ne voit la fiche d'un super-admin.", ""),
])

# ---------------------------------------------------------------- B
section("B. Ventes et paiements", "Les tests B se font dans l'ordre (les ventes de B1 servent à B3 et B8). Prévoir une photo quelconque (capture d'écran) comme preuve de paiement.", [
 ("B1", "Mode de paiement et numéro de transaction obligatoires", "P9, P11",
  [("V1","admin",[
    "Bouton bleu <b>+</b> en haut → <b>Vente rapide</b>.",
    "Client : en créer un (« Client Recette 1 », téléphone 690 00 00 01). Ajouter un produit/service à <b>20 000</b>. Avance : <b>5 000</b>.",
    "Laisser le mode de paiement vide → l'enregistrement est refusé (« Choisissez le mode de paiement »).",
    "Choisir <b>Orange Money</b> : les champs <b>Téléphone du payeur</b> et <b>N° de transaction</b> apparaissent. Remplir le téléphone, laisser le N° vide → refus.",
    "N° de transaction : <b>OM-RECETTE-0001</b>, joindre la photo de preuve → <b>Enregistrer</b>."])],
  "La vente est créée <b>en attente de validation</b> par la caissière (vente d'un commercial).", ""),
 ("B2", "Un numéro de transaction ne sert qu'une fois", "P11",
  [("V2","admin",[
    "Vente rapide de 10 000, avance 2 000, <b>Orange Money</b>, N° <b>om-recette-0001</b> (en minuscules), preuve jointe → refus « Ce numéro de transaction a déjà été utilisé ».",
    "Changer le mode en <b>MTN MoMo</b> avec le même numéro → accepté (autre opérateur = autre transaction)."])],
  "Même numéro + même opérateur refusé ; même numéro chez un autre opérateur accepté.", ""),
 ("B3", "La caissière valide la preuve ; le reçu porte le N° de transaction", "P11, point validé 10",
  [("CAI","admin",[
    "Menu <b>Paiements à valider</b> : la preuve de la vente de B1 affiche la référence <b>OM-RECETTE-0001</b>.",
    "<b>Accepter</b> → la facture passe <b>validée</b>, l'avance de 5 000 est encaissée.",
    "Ouvrir la facture → versement → <b>Reçu</b> : la ligne « N° de transaction : OM-RECETTE-0001 » est imprimée.",
    "Menu <b>Comptabilité</b> : la recette de 5 000 apparaît (point validé n°10)."])],
  "Validation, encaissement, reçu et comptabilité cohérents.", ""),
 ("B4", "Vente du directeur général : validée directement, sans file d'attente", "P13",
  [("DG","admin",[
    "Vente rapide de 15 000, avance 15 000, <b>Espèces</b>, joindre une preuve → Enregistrer : la facture est <b>validée</b> tout de suite."]),
   ("CAI","admin",[
    "Menu <b>Paiements à valider</b> : la preuve de cette vente du DG <b>n'apparaît pas</b>."])],
  "Plus de preuves « en attente » sur des ventes déjà validées.", ""),
 ("B5", "Vente du chef d'agence : en attente de la caissière", "point validé 9",
  [("CHA","admin",[
    "Vente rapide de 8 000, avance 8 000, Espèces, preuve jointe → la facture est <b>en attente de validation</b>."]),
   ("CAI","admin",["<b>Paiements à valider</b> : la preuve du chef d'agence apparaît → <b>Accepter</b>."])],
  "Le circuit de validation des chefs d'agence est inchangé.", ""),
 ("B6", "Date de vente verrouillée ; exception de la direction avec motif", "P2, P21",
  [("V1","admin",[
    "Agence → <b>Factures</b> → <b>Nouvelle facture</b> : le champ <b>Date</b> est grisé à la date du jour."]),
   ("DG","admin",[
    "Nouvelle facture : choisir la date d'<b>hier</b> → un champ <b>Motif</b> apparaît ; saisir « test » (moins de 10 caractères) → refus.",
    "Motif « Rattrapage d'une vente oubliée hier » → la facture est créée à la date d'hier.",
    "Menu <b>Audit</b> : une ligne « Dérogation de date (… → …) » avec le motif."])],
  "Seule la direction antidate, avec un motif tracé. Après la clôture de caisse (test C2), la même opération est refusée (« journée de caisse clôturée »).", ""),
 ("B7", "Tout le monde peut vendre ; vendeur général PEKEGNO", "P15, P4",
  [("V1","admin",[
    "Vente rapide : le champ <b>Vendeur</b> est prérempli avec <b>Paul Mbida</b> et modifiable.",
    "Taper « Sarah » → <b>Sarah Nkeng</b> proposée ; « Mikey » → la caissière proposée ; « Vendeur » → <b>Vendeur PEKEGNO</b> proposé ; « Michael » → le super-admin <b>n'est pas</b> proposé.",
    "Choisir <b>Sarah Nkeng</b>, vente de 6 000 en espèces avec preuve → Enregistrer."]),
   ("CAI","admin",["Accepter la preuve. La facture indique Sarah Nkeng comme vendeuse."])],
  "Tous les comptes du personnel (toutes agences) sont proposés, sauf le super-admin et les clients.", ""),
 ("B8", "Un seul paiement en attente à la fois", "P23",
  [("V1","admin",[
    "Ouvrir la facture de B1 (reste 15 000) → <b>Payer le reste</b> : 5 000 en <b>MTN MoMo</b>, N° <b>MP-RECETTE-0001</b>, preuve → envoyé (en attente).",
    "Refaire <b>Payer le reste</b> sur la même facture → refus « Un règlement est déjà en attente de validation »."]),
   ("CAI","admin",[
    "Ouvrir la même facture → <b>Encaisser</b> 1 000 en espèces → refus « Un paiement de cette vente attend déjà la validation… ».",
    "<b>Paiements à valider</b> → accepter la preuve MTN ; refaire <b>Encaisser</b> 1 000 → accepté."])],
  "Impossible d'encaisser deux fois le même montant.", ""),
 ("B9", "Vente validée non modifiable ; vente annulée visible", "points validés 3 et 8, à montrer en direct",
  [("V1","admin",["Ouvrir une facture validée : pas de bouton <b>Modifier</b>."]),
   ("DG","admin",[
    "Ouvrir la facture du DG (B4) → <b>Annuler</b> avec un motif.",
    "<b>Caisses du jour</b> : la caisse espèces a diminué de 15 000.",
    "<b>Factures</b> → filtre <b>Annulée</b> : la facture est toujours visible, avec son motif."])],
  "Annuler une vente annule son encaissement ; la vente reste visible.", ""),
 ("B10", "Un commercial vend à n'importe quel client", "correction du 03/12",
  [("V1","admin",[
    "Menu <b>Clients</b> : seuls les clients de Paul Mbida apparaissent.",
    "Vente rapide → champ <b>Client</b> : taper le nom d'un client suivi par un autre commercial (ex. « Jeanne » ou un client de la démonstration) → il est proposé ; les clients de Paul Mbida sont en tête de liste."])],
  "Pour vendre, tous les clients sont accessibles ; la page Clients reste limitée au portefeuille.", ""),
 ("B11", "Numéro de téléphone copié-collé", "correction du 03/12",
  [("V1","admin",[
    "Copier un numéro depuis WhatsApp ou un contact (il contient des espaces spéciaux), créer un client avec ce numéro → accepté (avant : « ne doit contenir que des chiffres… »).",
    "Saisir <b>656950045</b> à la main → accepté."])],
  "Les espaces insécables et caractères invisibles sont nettoyés automatiquement.", ""),
])

# ---------------------------------------------------------------- C
section("C. Dépenses et caisses", "", [
 ("C1", "Justificatif obligatoire ; une seule personne ne fait pas tout", "P12, point validé 4",
  [("CAI","admin",[
    "Menu <b>Comptabilité</b> → <b>Nouvelle transaction</b> → type <b>Sortie</b> : 2 000, catégorie « Fournitures », sans justificatif → enregistrer puis <b>Soumettre</b>.",
    "Onglet <b>Sorties à valider</b> → <b>Approuver</b> sa propre sortie → refus « Vous avez créé cette dépense : elle doit être approuvée par une autre personne »."]),
   ("CHA","admin",["<b>Comptabilité → Sorties à valider</b> → <b>Approuver</b> la sortie de la caissière."]),
   ("CAI","admin",[
    "<b>Payer</b> : la fenêtre affiche « Justificatif manquant » et le bouton reste grisé.",
    "Ajouter un justificatif (photo) → <b>Payer</b> depuis la caisse espèces → payé.",
    "Créer une sortie d'un montant supérieur au solde de la caisse, la faire approuver par le chef d'agence, essayer de la payer → refus « Solde insuffisant »."])],
  "Pas de paiement sans justificatif, pas d'auto-approbation, pas de caisse en négatif.", ""),
 ("C2", "Clôture du soir : attendu, compté, écart", "à montrer en direct, P1",
  [("CAI","admin",[
    "Menu <b>Caisses du jour</b> (ou Trésorerie → Clôtures) → caisse espèces → <b>Clôturer la caisse</b>.",
    "Saisir un montant compté <b>inférieur de 1 000</b> à l'attendu → la justification devient obligatoire → « Il manque 1 000, pièce rendue en trop » → valider.",
    "La clôture affiche <b>attendu / compté / écart (−1 000)</b>."]),
   ("CHA","admin",["Valider la clôture."]),
   ("DG","admin",[
    "Refaire le test B6 (facture datée d'hier) → refus : journée de caisse clôturée.",
    "Menu <b>Audit</b> : ligne « Clôture de la caisse … : attendu …, compté …, écart −1 000 »."]),
   ("CAI","admin",["<b>Rouvrir la caisse</b> pour la suite des tests."])],
  "La clôture montre les trois montants et bloque l'antidatage ; tout est au journal.", ""),
])

# ---------------------------------------------------------------- D
section("D. Vendeurs, commissions, classement", "", [
 ("D1", "Créer un compte commercial ne crée plus de doublon", "P16",
  [("SA","admin",[
    "<b>Utilisateurs</b> → créer « Yves Ndi », e-mail <b>kengnem070+v3@gmail.com</b>, rôle <b>Commercial</b>, agence des comptes de recette.",
    "Menu <b>Commerciaux</b> (de l'agence) : <b>une seule</b> fiche « Yves Ndi ».",
    "<b>Commerciaux → Ajouter</b> avec le même e-mail → la fiche existante est reprise (ou refus si elle existe déjà) : jamais deux fiches."])],
  "Une personne = une fiche vendeur.", "Doublons anciens : <code>doc/recette/local.sh artisan commercials:merge-duplicates</code> (simulation) puis <code>… --apply</code>."),
 ("D2", "Personnel non commercial : fiche vendeur à 10 %", "P14",
  [("SA","admin",[
    "<b>Paramètres → Général</b> : « Commission par défaut des employés » = <b>10</b>.",
    "Agence → <b>Commerciaux</b> (ou Employés) → <b>Ajouter</b> → choisir l'utilisatrice <b>Carole Ngo Bassa</b> (comptable) → commission proposée : <b>10 %</b> → enregistrer."]),
   ("V1","admin",["Vente rapide de 10 000 attribuée à <b>Carole Ngo Bassa</b> (champ Vendeur), espèces, preuve."]),
   ("CAI","admin",["Accepter la preuve."]),
   ("DG","admin",["<b>Commissions</b> : une commission de <b>1 000</b> (10 %) pour Carole Ngo Bassa."])],
  "Tout employé relié à sa fiche touche ses 10 %.", ""),
 ("D3", "Classement des meilleurs commerciaux par agence", "P17",
  [("DG","admin",[
    "<b>Tableau de bord</b> → panneau « Meilleurs commerciaux » : liste groupe.",
    "Sélecteur d'agence du panneau → choisir l'agence des comptes de recette : Paul Mbida, Sarah Nkeng… apparaissent avec leurs ventes de l'agence ; choisir une autre agence : la liste change."])],
  "Le classement suit l'agence de la vente.", ""),
 ("D4", "Recalcul des commissions : tâche de nuit", "P19",
  [("CHD","admin",[
    "Academy → <b>Formateurs</b> → <b>Eric Tchinda</b> : plus de bouton « Recalculer les commissions » ; mention « recalculées automatiquement chaque nuit (2 h) »."]),
   (None,"ssh",["Terminal : <code>doc/recette/local.sh artisan commissions:recalculate</code> → « N profil(s) traité(s), N commission(s) créée(s), 0 échec(s) »."])],
  "Plus d'erreur ; sur le serveur, le cron le fait chaque nuit à 2 h.", ""),
 ("D5", "Rapport des primes par commercial", "à montrer en direct",
  [("DG","admin",["Menu <b>Rapport commercial</b> → période du mois en cours : ventes, encaissé et primes de chaque commercial (Paul Mbida, Sarah Nkeng, Carole Ngo Bassa…)."])],
  "Les primes correspondent aux ventes de la recette.", ""),
 ("D6", "Primes du mois : calcul automatique (plus de bouton)", "correction du 03/12",
  [("SA","admin",["<b>Paramètres → Commissions</b> : le bloc « Primes du mois (paliers de CA) » n'a plus de bouton ; il indique le calcul automatique du 1er du mois à 5 h."]),
   (None,"ssh",["Terminal (pour ne pas attendre le 1er) : <code>doc/recette/local.sh artisan commissions:compute-period 2026-11</code> → primes de novembre créées dans <b>Commissions</b>, à valider puis payer. Relancer : aucun doublon."])],
  "Plus de calcul manuel ; la tâche planifiée s'en charge.", ""),
])

# ---------------------------------------------------------------- E
section("E. Catalogue, catégories, prospects", "", [
 ("E1", "Chaque catégorie dans sa branche (plus tout dans Store)", "P18, point validé 5",
  [("DG","admin",[
    "Vendre (vente rapide, espèces) un <b>service de la branche Academy ou Agency</b> du catalogue, puis le faire valider par la caissière.",
    "<b>Tableau de bord → Ventes par catégorie</b> : la vente est rangée dans sa branche (Academy / Agency), pas dans Store.",
    "Le total des catégories est égal au chiffre d'affaires affiché (point validé n°5)."])],
  "Ventilation juste et total inchangé.", ""),
 ("E2", "Prospect en double refusé", "P22",
  [("V1","admin",["<b>Prospects → Nouveau prospect</b> : « Awa Diop », téléphone <b>690 11 22 33</b>, e-mail <b>awa.diop@exemple.cm</b> → créé."]),
   ("V2","admin",[
    "Nouveau prospect « Fatou Bah », téléphone <b>+237690112233</b> → refus « Ce prospect existe déjà (même téléphone) : Awa Diop (suivi par Paul Mbida…) ».",
    "« Fatou Bah », e-mail <b>AWA.DIOP@exemple.cm</b> → refus (même e-mail).",
    "« Diop » / « Awa » (nom et prénom inversés) → refus (même nom complet).",
    "« Jeanne Mvondo » → refus « Cette personne est déjà cliente »."])],
  "Aucun doublon, quel que soit le format du numéro.", ""),
])

# ---------------------------------------------------------------- F
section("F. Formations, présences et certificats", "", [
 ("F0", "Signature et cachet du groupe (pour les certificats)", "point 10",
  [("SA","admin",[
    "<b>Paramètres → Signature &amp; cachet</b> : RCCM, titre « Directeur de certification », nom du signataire, puis téléverser une <b>signature</b> et un <b>cachet</b> en PNG sans fond → <b>Enregistrer</b>."])],
  "Les images s'affichent sur fond en damier (transparence conservée).", "Corrigé le 03/12 : enregistrer avec un champ vide (RCCM, signataire…) provoquait « null value in column value ». À retester."),
 ("F1", "Formation, inscription, protection contre la suppression", "P8",
  [("CHD","admin",[
    "<b>Formations → Nouvelle formation</b> « Excel Recette », prix 20 000, déployée dans 2 pays (Cameroun + Côte d'Ivoire).",
    "<b>Sessions → Nouvelle session</b> pour « Excel Recette » (agence de recette), formateur <b>Eric Tchinda</b>, du jour J à J+14."]),
   ("V1","admin",["<b>Inscriptions</b> → inscrire la cliente <b>Jeanne Mvondo</b> à « Excel Recette » (session ci-dessus), montant payé 20 000, espèces."]),
   ("CAI","admin",["Valider la vente de l'inscription (Paiements à valider)."]),
   ("CHD","admin",[
    "<b>Formations</b> → supprimer « Excel Recette » → refus « Cette formation a 1 inscrit(s) : elle ne peut pas être supprimée ».",
    "Modifier une formation déployée et <b>décocher un pays</b> dont l'agence a des inscrits → avertissement : la copie est conservée."])],
  "Une formation avec inscrits ne disparaît jamais.", ""),
 ("F2", "Présences et admission mixte", "certificats",
  [("FOR","admin",[
    "<b>Mes formations → Sessions</b> → session « Excel Recette » → <b>Feuille de présence</b> : 2 séances à 2 dates, Jeanne présente aux deux.",
    "Lien <b>Admissions &amp; certificats</b> (🏅) : Jeanne 2/2, 100 %.",
    "Seuil 70 % → <b>Cocher ceux à 70 % et plus</b> (Jeanne cochée, rien n'est encore enregistré) → décocher puis recocher pour essayer → <b>Enregistrer les admis</b>."])],
  "Le critère coche, le formateur ajuste, l'enregistrement fige les admis (mode « critère » ou « formateur » affiché).", ""),
 ("F3", "Délivrer, télécharger et imprimer les certificats", "certificats",
  [("CHD","admin",[
    "Session « Excel Recette » → 🏅 → <b>Délivrer les certificats (1)</b> → numéro <b>PEK-2026-xxxxx</b>.",
    "<b>Télécharger tous (PDF)</b> : A4 paysage, fond bleu/or, nom en majuscules, formation, dates « Du … au … », numéro, délivré le, <b>valable jusqu'au</b> (+3 ans), QR code, signature + cachet de F0.",
    "<b>Imprimer (A4)</b> : le PDF s'ouvre prêt à imprimer."])],
  "Certificat conforme au modèle, validité 3 ans.", ""),
 ("F4", "Vérification publique (QR code et recherche)", "certificats",
  [(None,"client",[
    "Scanner le QR code du certificat avec un téléphone : il affiche l'adresse <code>http://localhost:5176/verifier-certificat/PEK-2026-…</code> (en local le téléphone ne peut pas l'ouvrir ; sur le serveur, ce sera public.pekegnogroup.com). Ouvrir cette adresse sur le PC → fiche <b>Statut : Valide</b>, nom, formation, dates.",
    "Sur <a href=\"http://localhost:5176/verifier-certificat\">localhost:5176/verifier-certificat</a>, rechercher « mvondo » puis le numéro du certificat → la même fiche ; bouton <b>Imprimer / Sauvegarder</b>.",
    "Rechercher « PEK-2026-99999 » → « Aucun certificat trouvé »."])],
  "Vérification sans connexion, par QR ou par nom.", ""),
 ("F5", "Révocation", "certificats",
  [("CHD","admin",["Menu <b>Certificats</b> → révoquer le certificat de Jeanne, motif « Test de révocation »."]),
   (None,"client",["Rouvrir l'adresse du QR code : <b>Statut : Révoqué</b> et le motif. Le PDF téléchargé porte la mention « RÉVOQUÉ »."])],
  "Un certificat révoqué est signalé partout.", ""),
 ("F6", "Nettoyage des sessions vides de l'Académie", "à montrer en direct",
  [], "", "<b>Non livré</b> : aucune commande de nettoyage n'existe encore (reste à faire)."),
])

# ---------------------------------------------------------------- G
section("G. Factures : cachet et signature", "", [
 ("G1", "Cachet et signature selon l'émetteur", "P10",
  [("SA","admin",[
    "Ouvrir une facture de l'agence de recette → <b>Imprimer</b> : cachet et signature du <b>groupe</b> (F0), « PEKEGNO Group » au-dessus.",
    "<b>Pays → Cameroun → Modèle de facture</b> : téléverser un cachet et une signature de direction → la même facture affiche « La Direction » et ces images."]),
   ("CHA","admin",[
    "<b>Mon agence → Paramètres</b> → « Cachet et signature sur les factures » : téléverser un cachet d'agence → la facture affiche « L'Agence … ».",
    "Un département de l'agence (Paramètres du département) avec son cachet : ses ventes affichent « Le Département … »."])],
  "Ordre : département → agence → direction → groupe ; le reçu de versement suit la même règle.", ""),
])

# ---------------------------------------------------------------- H
section("H. Journal d'activité", "", [
 ("H1", "Qui a fait quoi", "P1",
  [("DG","admin",[
    "Menu <b>Audit</b> : retrouver les lignes des tests précédents — ventes, validations, dépense (création, approbation, paiement), clôture avec écart, changement de rôle, suppression refusée… avec l'auteur, l'agence et l'heure.",
    "Filtrer par utilisateur « Paul Mbida » : seules ses actions."]),
   ("SA","admin",["Menu <b>Audit</b> : les actions faites avec le compte super-admin (F0, D1, G1) apparaissent ici."])],
  "Chaque action laisse une trace lisible en français.",
  "Décision du 14/11 conservée : le directeur général <b>ne voit pas</b> les actions faites avec un compte super-admin. À reconfirmer avec le client."),
])

# ---------------------------------------------------------------- I
section("I. Site client", "", [
 ("I1", "Site public et espace client", "site client",
  [(None,"client",[
    "Ouvrir <a href=\"http://localhost:5176\">localhost:5176</a> : logo et icône d'onglet Pekegno, catalogue rempli (Formations, Produits, Packages), lien « Vérifier un certificat » en haut."]),
   ("CLI","client",[
    "<b>Connexion</b> → <b>Mon compte → Factures</b> : la facture de l'inscription « Excel Recette » est visible.",
    "Sur une facture avec un reste à payer, envoyer une preuve en Orange Money <b>sans référence</b> → refus (N° de transaction obligatoire)."])],
  "Le site public lit bien le backend.", ""),
])

# ---------------------------------------------------------------- J
section("J. À faire en dernier", "Ce test oblige tout le personnel à changer de mot de passe : le lancer à la fin.", [
 ("J1", "Obliger tous les utilisateurs à changer leur mot de passe", "P5",
  [(None,"ssh",[
    "Terminal : <code>doc/recette/local.sh artisan users:force-password-change --dry-run</code> → nombre de comptes concernés (clients exclus).",
    "<code>doc/recette/local.sh artisan users:force-password-change</code> pour l'appliquer."]),
   ("V2","admin",["Se connecter : changement de mot de passe imposé, comme en A2."])],
  "Tout le personnel doit choisir un nouveau mot de passe à sa prochaine connexion.", ""),
])

# Résultats de la recette (Mike, 03/12/2026)
OK_MIKE = ["A1","A2","A3","A4","A5","A6","A7","A8","B10","B11","F0","B1","B3","B4","B5","B6","B7","B8","B9",
           "D1","D2","D3","D4","D5","E1","E2","F1","F2","F3","F4","F5","H1","I1","J1"]
STATUS = {t: ("ok", "OK — testé par Mike le 03/12") for t in OK_MIKE}
STATUS["B2"] = ("ok", "OK — revérifié le 03/12 sur l'API locale (même n° + même opérateur refusé, autre opérateur accepté)")
STATUS["F6"] = ("ko", "Non livré")
for t in ["D6"]:
    STATUS[t] = ("todo", "Nouveau (03/12) — à tester")

# ================================================================= HTML
def render():
    css = """
@page { size: A4; margin: 14mm 13mm 16mm; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9.6pt; color:#1f2937; line-height:1.42 }
h1 { font-size: 22pt; color:#0f3a8a; margin:0 }
h2 { font-size: 14pt; color:#0f3a8a; border-bottom:2px solid #00AEEF; padding-bottom:3px; margin:18px 0 8px; page-break-after: avoid }
h3 { font-size: 11pt; margin:0 }
.sub { color:#6b7280 } a { color:#0f5fbf }
.box { border:1px solid #d1d5db; border-radius:8px; padding:10px 12px; margin:10px 0; background:#fff }
.warn { background:#fff7ed; border-left:4px solid #f59e0b; padding:8px 12px; margin:8px 0 }
.info { background:#eff8ff; border-left:4px solid #00AEEF; padding:8px 12px; margin:8px 0 }
.test { border:1px solid #e5e7eb; border-radius:8px; padding:9px 11px; margin:10px 0; page-break-inside: avoid }
.test .head { display:flex; justify-content:space-between; align-items:baseline; gap:8px }
.id { display:inline-block; background:#0f3a8a; color:#fff; border-radius:4px; padding:0 6px; font-weight:bold; margin-right:6px }
.pts { color:#6b7280; font-size:8.5pt; white-space:nowrap }
.who { background:#f3f4f6; border-radius:6px; padding:5px 8px; margin:7px 0 4px; font-size:9pt }
.tag { background:#00AEEF; color:#fff; border-radius:3px; padding:0 5px; font-size:8pt; margin-right:4px }
.ssh { background:#111827; color:#fff; border-radius:3px; padding:0 5px; font-size:8pt; margin-right:4px }
ol { margin:3px 0 3px 18px; padding:0 } li { margin:2px 0 }
.exp { margin-top:5px } .exp b.l { color:#047857 }
.note { margin-top:4px; font-size:8.8pt; color:#92400e }
.check { margin-top:6px; font-size:9pt; color:#374151 } .st { border-radius:4px; padding:1px 7px; font-size:8.3pt; font-weight:bold; margin:4px 0 0; display:inline-block }
.st.ok { background:#d1fae5; color:#065f46 } .st.todo { background:#fef3c7; color:#92400e } .st.ko { background:#fee2e2; color:#991b1b }
.check span { display:inline-block; width:11px; height:11px; border:1.5px solid #6b7280; border-radius:2px; vertical-align:-1px; margin:0 3px 0 10px }
table { width:100%; border-collapse:collapse; font-size:8.8pt } th { background:#0f3a8a; color:#fff; text-align:left; padding:4px 5px }
td { border-bottom:1px solid #e5e7eb; padding:4px 5px; vertical-align:top } code { background:#f3f4f6; padding:0 3px; font-size:8.6pt }
pre { background:#111827; color:#e5e7eb; padding:8px 10px; border-radius:6px; font-size:8.4pt; white-space:pre-wrap }
.pb { page-break-before: always }
"""
    out = [f"<!doctype html><html lang=fr><head><meta charset=utf-8><title>Cahier de test PEKEGNO — 03/12/2026</title><style>{css}</style></head><body>"]
    out.append("""<h1>PEKEGNO — Cahier de test</h1>
<div class=sub>Test <b>en local</b> sur le poste de Mike (branche <code>corrections</code>) · 03/12/2026 · toutes les corrections du retour client du 01/12 + certificats</div>
<div class=info><b>Comment utiliser ce cahier.</b> Faire d'abord la <b>préparation</b> (2 commandes). Ensuite chaque test indique
<b>avec quel compte se connecter</b> (e-mail et mot de passe), quoi faire pas à pas et le résultat attendu. Cocher OK / KO et noter
la remarque. Les tests d'une même section se font dans l'ordre.</div>
<table><tr><th>Application</th><th>Adresse (sur le poste local)</th></tr>
<tr><td>Plateforme (personnel)</td><td><a href="http://localhost:5175">http://localhost:5175</a></td></tr>
<tr><td>Site client (public, vérification des certificats)</td><td><a href="http://localhost:5176">http://localhost:5176</a></td></tr></table>
<div class=box><b>Mot de passe de tous les comptes de recette : <code>Pekegno@2026</code></b><br>
Les adresses « <code>…+xx@gmail.com</code> » sont des <b>alias Gmail</b> : leurs e-mails arrivent dans la boîte principale
(<code>kengnem070+v1@gmail.com</code> → boîte <code>kengnem070@gmail.com</code>). Les comptes marqués « 2FA » reçoivent un code
à 6 chiffres par e-mail à chaque connexion (penser aux spams). Toujours écrire <b>localhost</b> dans le navigateur, pas 127.0.0.1.</div>""")
    out.append("<h3 style='margin-top:12px'>Comptes de recette</h3><table><tr><th>Rôle</th><th>Nom</th><th>E-mail (connexion)</th><th>Boîte de réception</th><th>2FA</th></tr>")
    for k,(email,role,name,tfa) in ACC.items():
        out.append(f"<tr><td>{role}</td><td>{name}</td><td><b>{email}</b></td><td>{inbox(k)}</td><td>{tfa}</td></tr>")
    out.append("</table><div class=note>Tous ces comptes sont rattachés à la même agence (affichée par la commande de création), et le chef de département / le formateur à son département Academy. La cliente se connecte sur le site client.</div>")

    out.append("""<h2 class=pb>0. Préparation (sur le poste de Mike)</h2>
<div class=info>Tout se passe dans un terminal, dans le dossier du projet : <code>cd ~/Documents/PEKEGNO/pekegno</code>.
La recette utilise <b>sa propre base</b> (conteneur Docker <code>pekegno-recette-pg</code>) : la base de développement n'est jamais touchée.</div>
<ol>
<li><b>Récupérer le code</b> : <code>git pull origin corrections</code></li>
<li><b>Créer la base de recette</b> (base vierge + données de démonstration + 13 comptes de recette, quelques minutes) :
<pre>doc/recette/local.sh reset</pre>
 À relancer pour <b>recommencer la recette de zéro</b>. Les comptes existants avec les e-mails de recette sont supprimés puis recréés.</li>
<li><b>Lancer l'application</b> (API, plateforme, site client) :
<pre>doc/recette/local.sh start</pre>
 Ouvrir <a href="http://localhost:5175">http://localhost:5175</a>. Pour tout arrêter : <code>doc/recette/local.sh stop</code>.</li>
<li><b>Vérifier l'envoi d'e-mails</b> : se connecter avec <b>mikeyken848@gmail.com</b> / <b>Pekegno@2026</b> → un code arrive dans la boîte mikeyken848 (expéditeur : mikeyken848@gmail.com).</li>
</ol>
<div class=warn><b>E-mails.</b> En local, les e-mails partent <b>vraiment</b>, par le compte Gmail configuré dans <code>backend/.env</code>
(mikeyken848@gmail.com). Les comptes fictifs de la démonstration ont été mis en <code>@pekegno.invalid</code> : aucun e-mail ne part vers des inconnus,
et les e-mails aux clients restent coupés. <b>Si Gmail refuse l'envoi</b> (aucun code reçu) : arrêter puis relancer avec
<code>MAIL=log doc/recette/local.sh start</code>, et lire chaque e-mail (code, lien, mot de passe) avec
<code>doc/recette/local.sh mails kengnem070+v2@gmail.com</code>.</div>
<div class=box><b>Tâches planifiées (sur le serveur).</b> En local elles ne tournent pas toutes seules : les tests concernés donnent la commande à lancer.
Sur le serveur, une seule ligne de cron (cPanel → Tâches cron, <b>toutes les minutes</b>) les déclenche toutes :
<pre>cd /home/sc1fopa5058/repositories/pekegno_test/backend &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</pre>
<table><tr><th>Tâche</th><th>Quand</th><th>Rôle</th></tr>
<tr><td><code>commissions:compute-period</code></td><td>le 1er du mois à 5 h</td><td>primes du mois écoulé (paliers de CA, objectif des chefs) — remplace le bouton</td></tr>
<tr><td><code>commissions:recalculate</code></td><td>chaque nuit à 2 h</td><td>commissions manquantes des paiements — remplace le bouton de la fiche formateur</td></tr>
<tr><td><code>treasury:auto-close</code> / <code>auto-reopen</code></td><td>chaque minute</td><td>clôture et réouverture automatiques des caisses</td></tr>
<tr><td>rappels, échéances, statuts</td><td>chaque jour (6 h – 6 h 45)</td><td>abonnements, contrats, factures échues, sessions</td></tr></table>
Liste complète : <code>php artisan schedule:list</code>.</div>
<div class=info>Les comptes de recette sont tous dans l'agence <b>« Agence Principale Douala »</b> (département <b>« Academy Douala »</b> pour la chef de
département et le formateur). La démonstration contient déjà des clients, un catalogue, des formations et des caisses.</div>""")

    for title, intro, tests in SECTIONS:
        out.append(f"<h2>{title}</h2>")
        if intro: out.append(f"<div class=sub style='margin-bottom:6px'>{intro}</div>")
        for (tid, ttitle, pts, steps, expected, note) in tests:
            out.append(f"<div class=test><div class=head><h3><span class=id>{tid}</span>{ttitle}</h3><span class=pts>{pts}</span></div>")
            if tid in STATUS:
                kind, label = STATUS[tid]
                out.append(f"<div class='st {kind}'>{'✔' if kind == 'ok' else ('✘' if kind == 'ko' else '●')} {label}</div>")
            for (acc, site, items) in steps:
                if acc:
                    out.append(who(acc, site))
                elif site == "ssh":
                    out.append("<div class=who><span class=ssh>Terminal</span> dans le dossier du projet <code>~/Documents/PEKEGNO/pekegno</code> (pas de compte)</div>")
                elif site == "client":
                    out.append("<div class=who><span class=tag>Sans connexion</span> navigateur ou téléphone</div>")
                else:
                    out.append("<div class=who><span class=tag>Sans connexion</span> page de connexion de localhost:5175</div>")
                out.append("<ol>"+"".join(f"<li>{s}</li>" for s in items)+"</ol>")
            if expected:
                out.append(f"<div class=exp><b class=l>Attendu :</b> {expected}</div>")
            if note:
                out.append(f"<div class=note>{note}</div>")
            out.append("<div class=check>Résultat :<span></span>OK<span></span>KO &nbsp; Remarque : ………………………………………………………………</div></div>")

    out.append("""<h2>Récapitulatif</h2><table><tr><th>Point du client</th><th>Tests</th></tr>
<tr><td>P1 journal</td><td>H1 (+ B6, C2)</td></tr><tr><td>P2 / P21 dates</td><td>B6, C2</td></tr>
<tr><td>P3 / P5 mots de passe</td><td>A2, A4, J1</td></tr><tr><td>P4 vendeur PEKEGNO</td><td>B7</td></tr>
<tr><td>P6 2FA</td><td>A1</td></tr><tr><td>P7 comptes génériques</td><td>A6</td></tr>
<tr><td>P8 formations protégées</td><td>F1</td></tr><tr><td>P9 / P11 paiement</td><td>B1, B2, B3, I1</td></tr>
<tr><td>P10 cachet / signature</td><td>F0, G1</td></tr><tr><td>P12 dépenses</td><td>C1</td></tr>
<tr><td>P13 preuves en attente</td><td>B4</td></tr><tr><td>P14 / P16 fiches vendeurs</td><td>D1, D2</td></tr>
<tr><td>P15 tout le monde vend</td><td>B7</td></tr><tr><td>P17 classement</td><td>D3</td></tr>
<tr><td>P18 catégories</td><td>E1</td></tr><tr><td>P19 commissions</td><td>D4</td></tr>
<tr><td>P20 rôles</td><td>A4</td></tr><tr><td>P22 prospects</td><td>E2</td></tr><tr><td>P23 paiement en attente</td><td>B8</td></tr>
<tr><td>Certificats</td><td>F0 à F5</td></tr><tr><td>À montrer en direct</td><td>A5 (non conforme), B9, C2, D5, F6 (non livré)</td></tr>
</table>""")
    out.append("</body></html>")
    return "\n".join(out)

if __name__ == "__main__":
    here = os.path.dirname(os.path.abspath(__file__))
    path = os.path.join(here, "cahier-de-test-2026-12-03.html")
    open(path, "w", encoding="utf-8").write(render())
    print(path)
    # PDF : google-chrome --headless=new --no-pdf-header-footer --print-to-pdf=CAHIER_DE_TEST_2026-12-03.pdf file://<path>
