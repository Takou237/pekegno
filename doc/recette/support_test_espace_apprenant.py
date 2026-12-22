# -*- coding: utf-8 -*-
"""
Génère le support de test du 22/12/2026 — Espace apprenant, retours de session
et examens en ligne (HTML -> PDF via Chrome headless).
  python3 doc/recette/support_test_espace_apprenant.py
"""
import os

PWD = "Pekegno@2026"
ADMIN = "http://localhost:5175"
CLIENT = "http://localhost:5176"


def esc(s):
    return s.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")


def staff_who(email, name, role, tfa=False, action="Se connecter"):
    inbox = email.split("@")[0].split("+")[0] + "@gmail.com"
    extra = f" — code 2FA envoyé par e-mail (boîte <code>{inbox}</code>)" if tfa else " — pas de 2FA"
    return (f'<div class="who"><span class="tag">{action} — plateforme</span> {role} · <b>{name}</b> — '
            f'<b>{email}</b> / <code>{PWD}</code> sur <a href="{ADMIN}">localhost:5175</a>{extra}</div>')


def client_who(email, name, role="Apprenante", action="Se connecter"):
    return (f'<div class="who"><span class="tag">{action} — site client</span> {role} · <b>{name}</b> — '
            f'<b>{email}</b> / <code>{PWD}</code> sur <a href="{CLIENT}">localhost:5176</a> — pas de 2FA</div>')


def terminal_who(text):
    return f'<div class="who"><span class="ssh">Terminal</span> {text}</div>'


MICHAEL = staff_who("michaelkengne7@gmail.com", "Michael Kengne", "Super-admin", tfa=True)
MICHAEL_NO_TFA = staff_who("michaelkengne7@gmail.com", "Michael Kengne", "Super-admin", tfa=True, action="Se reconnecter")
ERIC = staff_who("mikeyken848+f1@gmail.com", "Eric Tchinda", "Formateur")
JEANNE = client_who("michaelkengne7+cl@gmail.com", "Jeanne Mvondo")
AMINA = client_who("michaelkengne7+cl2@gmail.com", "Amina Ngo")

# Tous les comptes de recette (doc/recette/local.sh reset + seed_examens.sh), vérifiés sur la base le 22/12.
# (rôle, nom, e-mail de connexion, 2FA, site, droits sur les nouvelles fonctions)
ALL_ACCOUNTS = [
    ("Super-admin", "Michael Kengne", "michaelkengne7@gmail.com", True, ADMIN,
     "Tout : créer / modifier / publier les examens, retours de session, admissions, délivrance des certificats"),
    ("Directeur général", "Mike Kengne", "kengnem070@gmail.com", True, ADMIN,
     "Créer / publier les examens, retours de session, admissions, délivrance des certificats"),
    ("Directeur (pays)", "Daniel Essomba", "kengnem070+dir@gmail.com", True, ADMIN,
     "Créer / publier les examens, retours de session, admissions, délivrance des certificats"),
    ("Chef d'agence", "Alain Fotso", "michaelkengne7+ca@gmail.com", True, ADMIN,
     "Créer / publier les examens, retours de session, admissions, délivrance des certificats"),
    ("Chef de département Academy", "Brigitte Ondoa", "michaelkengne7+cd@gmail.com", True, ADMIN,
     "Créer / publier les examens, retours de session, admissions, délivrance des certificats"),
    ("Formateur (formateur de la session démo)", "Eric Tchinda", "mikeyken848+f1@gmail.com", False, ADMIN,
     "Créer / modifier / publier les examens des formations qu'il anime (Formations → Examens) ; admissions de ses sessions (Sessions → Admissions &amp; certificats) ; consulte les certificats sans les délivrer"),
    ("Commercial", "Paul Mbida", "kengnem070+v1@gmail.com", False, ADMIN,
     "Retours de session en lecture ; aucun accès aux examens (bonnes réponses), bouton Examens masqué"),
    ("Commercial", "Sarah Nkeng", "kengnem070+v2@gmail.com", False, ADMIN,
     "Retours de session en lecture ; aucun accès aux examens (bonnes réponses), bouton Examens masqué"),
    ("Commercial (1re connexion)", "Hervé Kamga", "kengnem070+nv@gmail.com", False, ADMIN,
     "Changement de mot de passe imposé à la 1re connexion ; ensuite mêmes droits que les commerciaux"),
    ("Community manager", "Linda Abena", "mikeyken848+cm@gmail.com", False, ADMIN,
     "Retours de session en lecture ; aucun accès aux examens (bonnes réponses), bouton Examens masqué"),
    ("Caissière", "Mikey Ken", "mikeyken848@gmail.com", True, ADMIN,
     "Aucun droit sur les examens ni les retours de session : boutons masqués, accès refusé par le serveur (voir F3)"),
    ("Comptable", "Carole Ngo Bassa", "mikeyken848+cpt@gmail.com", True, ADMIN,
     "Aucun droit sur les examens ni les retours de session : boutons masqués, accès refusé par le serveur (voir F3)"),
    ("Apprenante (cliente CL-00001)", "Jeanne Mvondo", "michaelkengne7+cl@gmail.com", False, CLIENT,
     "Espace apprenant : Mes sessions (validation + observation), Mes examens, fiche apprenant"),
    ("Apprenante (cliente CL-00002)", "Amina Ngo", "michaelkengne7+cl2@gmail.com", False, CLIENT,
     "Espace apprenant : Mes sessions (validation + observation), Mes examens, fiche apprenant"),
]


def accounts_table():
    rows = []
    for role, name, email, tfa, site, rights in ALL_ACCOUNTS:
        site_name = "Plateforme" if site == ADMIN else "Site client"
        rows.append(f'<tr><td>{role}<br><span class=small>{name}</span></td><td style="word-break:break-all"><b>{email}</b></td>'
                    f'<td>{"oui" if tfa else "non"}</td><td><a href="{site}">{site_name}</a></td><td>{rights}</td></tr>')
    return ('<table style="table-layout:fixed;font-size:8.2pt"><col style="width:19%"><col style="width:31%"><col style="width:6%">'
            '<col style="width:11%"><col style="width:33%">'
            "<tr><th>Rôle / nom</th><th>Identifiant de connexion (e-mail)</th><th>2FA</th><th>Site</th>"
            "<th>Ce que le compte permet de tester ici</th></tr>" + "".join(rows) + "</table>")


SECTIONS = []


def section(title, intro, tests):
    SECTIONS.append((title, intro, tests))


# ---------------------------------------------------------------------------
section("A. Retours de session", "Premier parcours : l'apprenante valide la session suivie, puis l'équipe consulte la synthèse. Les tests A se font dans l'ordre.", [
    ("A1", "Jeanne valide la session avec observation et note", [
        (JEANNE, [
            "Menu <b>Mes sessions</b>.",
            "Sur la carte <b>Formation Démo — Examens en ligne</b> (18/12/2026 — 21/12/2026) : badge <b>À valider</b>, champ <b>Votre observation sur la formation</b>, liste <b>Note de satisfaction</b> (1 à 5), bouton <b>Valider la session</b> désactivé.",
            "Saisir <code>Super</code> dans l'observation : le message <b>« L’observation doit contenir au moins 10 caractères. »</b> apparaît et le bouton reste désactivé.",
            "Remplacer par <code>Formation très claire et pratique, merci !</code>, choisir <b>5 / 5</b> : le bouton <b>Valider la session</b> s'active.",
            "Cliquer <b>Valider la session</b>.",
        ]),
    ], "Toast <b>« Merci, votre validation a été enregistrée. »</b> ; la carte passe au badge vert <b>Session validée</b> et affiche <b>Note de satisfaction : 5 / 5</b>, la date du jour et l'observation. Les champs de saisie disparaissent. Après rechargement de la page (F5), la validation est toujours là et n'est pas modifiable.", ""),
    ("A2", "L'équipe consulte les retours de session", [
        (MICHAEL, [
            "Vérifier en haut : Pays <b>Cameroun</b>, Agence <b>Agence Principale Douala</b>, Département <b>Academy Douala</b>.",
            "Menu <b>Formations</b> → ouvrir la carte <b>Formation Démo — Examens en ligne</b> → onglet <b>Observations</b> : l'observation de Jeanne y figure (section <b>Observations des apprenants</b>, note <b>5 / 5</b>) et le compteur de l'onglet vaut <b>1</b>.",
            "Sur la même fiche, cliquer le bouton <b>Retours de session</b>.",
        ]),
    ], "Titre <b>Retours de session</b>, sous-titre <b>Formation Démo — Examens en ligne — DEMO-EXAM-001</b>. Quatre indicateurs : <b>Satisfaction moyenne 5.0 / 5</b>, <b>Sessions 1</b>, <b>Validations 1 / 2</b>, <b>Observations 1</b>. Tableau <b>Par session</b> : date <b>18 déc. 2026</b>, formateur <b>Eric Tchinda</b>, validations <b>1 / 2</b>, satisfaction <b>5.0 / 5</b>, non validées <b>Amina Ngo</b>. Section <b>Observations des apprenants</b> : <b>Jeanne Mvondo</b>, <b>5 / 5</b>, date du jour, <b>Session du 18 déc. 2026</b>, texte <b>Formation très claire et pratique, merci !</b>.", ""),
    ("A3", "Amina valide à son tour : agrégation des notes", [
        (AMINA, [
            "Se connecter sur <a href=\"http://localhost:5176\">localhost:5176</a> (se déconnecter de Jeanne si nécessaire).",
            "Menu <b>Mes sessions</b> → saisir <code>Session intéressante et bien animée.</code>, choisir <b>4 / 5</b>, cliquer <b>Valider la session</b>.",
        ]),
        (MICHAEL_NO_TFA, [
            "Revenir sur l'onglet de la plateforme et recharger la page <b>Retours de session</b>.",
        ]),
    ], "Côté Amina : toast de succès et badge <b>Session validée</b> (4 / 5). Côté staff : <b>Satisfaction moyenne 4.5 / 5</b>, <b>Validations 2 / 2</b>, <b>Observations 2</b> ; le tableau affiche <b>2 / 2</b>, <b>4.5 / 5</b>, et <b>—</b> dans « Non validées » ; les deux observations sont listées.", "Ces valeurs agrégées (4,5 / 5) ne sont vraies que si A1 et A3 ont été réalisés sur la base de recette fraîche."),
])


# ---------------------------------------------------------------------------
section("B. Examens côté équipe", "Deuxième parcours : création, relecture, modification et publication d'un examen QCM, puis contrôle des droits et du blocage des admissions. Ne créez qu'un seul examen : il n'existe pas de suppression dans l'interface.", [
    ("B1", "Créer l'examen en brouillon", [
        (MICHAEL, [
            "Menu <b>Formations</b> → <b>Formation Démo — Examens en ligne</b> → bouton <b>Examens</b>. État initial : message <b>Aucun examen pour cette formation.</b> et bouton <b>Nouvel examen</b>.",
            "Cliquer <b>Nouvel examen</b>. Renseigner : <b>Titre de l'examen</b> = <code>Examen final — Démo</code> ; <b>Durée (minutes)</b> = <code>15</code> ; <b>Score de réussite (%)</b> = <code>60</code> ; <b>Tentatives maximales</b> = <code>2</code>.",
            "<b>Question 1</b> (Choix unique) : <b>remplacer la valeur par défaut 1 du champ Points par <code>2</code></b> ; énoncé <code>Quelle est la capitale du Cameroun ?</code> ; Choix A <code>Douala</code> ; Choix B <code>Yaoundé</code> ; <b>Ajouter un choix</b> → Choix C <code>Bafoussam</code>. Ne cocher aucun <b>Correct</b>, puis cliquer <b>Enregistrer</b>.",
            "Attendu intermédiaire : la fenêtre reste ouverte et affiche <b>Question 1 : indiquez au moins une bonne réponse.</b>",
            "Cocher <b>Correct</b> sur le choix B <code>Yaoundé</code> (si vous cochez A puis B, A doit se décocher automatiquement : une seule bonne réponse en choix unique).",
            "Cliquer <b>Ajouter une question</b> → <b>Question 2</b> : énoncé <code>Quelles villes sont au Cameroun ?</code> ; <b>Type de question</b> = <b>Choix multiples</b> ; <b>Points</b> = <code>1</code>.",
            "Choix A <code>Lyon</code> ; Choix B <code>Douala</code> ; <b>Ajouter un choix</b> → Choix C <code>Bamako</code> ; <b>Ajouter un choix</b> → Choix D <code>Yaoundé</code>. Cocher <b>Correct</b> sur <code>Douala</code> et <code>Yaoundé</code> uniquement.",
            "Cliquer <b>Enregistrer</b>.",
        ]),
    ], "La fenêtre se ferme, toast <b>« Enregistré avec succès. »</b>. La page affiche la carte <b>Examen final — Démo</b> avec badge <b>Brouillon</b>, ligne <b>15 min · réussite à 60 % · 2 tentative(s) · 2 question(s)</b>, boutons <b>Modifier</b> et <b>Publier</b>, et le repli <b>Voir les 2 question(s)</b>.", "Si vous aviez laissé « Correct » vide, l'examen n'est pas créé : corriger puis enregistrer."),
    ("B2", "Relire le brouillon et ses bonnes réponses", [
        (MICHAEL, [
            "Cliquer sur <b>Voir les 2 question(s)</b>.",
        ]),
    ], "<b>Question 1</b> : <b>1. Quelle est la capitale du Cameroun ?</b>, à droite <b>Choix unique · 2 pt</b> ; <b>Douala</b>, <b>Yaoundé</b> et <b>Bafoussam</b> sont listés, seul <b>Yaoundé</b> est en vert avec une coche. <b>Question 2</b> : <b>2. Quelles villes sont au Cameroun ?</b>, <b>Choix multiples · 1 pt</b> ; <b>Douala</b> et <b>Yaoundé</b> sont en vert avec une coche, <b>Lyon</b> et <b>Bamako</b> sans coche.", ""),
    ("B3", "Modifier un examen en brouillon", [
        (MICHAEL, [
            "Cliquer <b>Modifier</b> : la fenêtre <b>Modifier l'examen</b> reprend le titre, 15 min, 60 %, 2 tentatives, les 2 questions, les 4 choix, les types et les cases <b>Correct</b> cochées.",
            "Changer le titre en <code>Examen final — Démo modifié</code> → <b>Enregistrer</b> : la carte porte le nouveau titre et le toast <b>« Enregistré avec succès. »</b> s'affiche.",
            "Rouvrir <b>Modifier</b>, remettre <code>Examen final — Démo</code> → <b>Enregistrer</b>. Recharger la page : le titre d'origine et les 2 questions sont conservés.",
        ]),
    ], "La modification d'un brouillon est enregistrée et persiste après rechargement ; les questions et les bonnes réponses ne sont pas perdues.", "Un examen publié ne peut plus être modifié : boutons Modifier/Publier absents et refus serveur « Seul un examen en brouillon peut être modifié. »"),
    ("B4", "Un brouillon n'est pas visible par l'apprenante", [
        (JEANNE, [
            "Ouvrir <a href=\"http://localhost:5176\">localhost:5176</a>, se connecter si besoin en Jeanne, puis menu <b>Mes examens</b>.",
        ]),
    ], "La page <b>Mes examens</b> affiche <b>Aucun examen disponible pour le moment.</b> : un examen en brouillon n'est jamais exposé côté apprenant.", "À refaire avant B5 : si vous avez déjà publié, ce message ne s'affiche plus."),
    ("B5", "Publier l'examen", [
        (MICHAEL_NO_TFA, [
            "Revenir sur la plateforme → <b>Examens</b> de la formation → cliquer <b>Publier</b> sur la carte.",
            "Recharger la page.",
        ]),
    ], "Toast <b>« Examen « Examen final — Démo » publié. »</b> ; badge <b>Publié</b> ; les boutons <b>Modifier</b> et <b>Publier</b> disparaissent ; le repli <b>Voir les 2 question(s)</b> reste disponible (avec les bonnes réponses) ; aucun bouton de suppression n'existe. Après rechargement, l'examen reste publié.", ""),
    ("B6", "Droits du formateur sur les examens de sa formation", [
        (ERIC, [
            "Sur la plateforme, se déconnecter de Michael puis se connecter avec Eric Tchinda (pas de 2FA).",
            "Eric arrive dans son espace formateur (<code>/formateur</code>). Ouvrir le menu <b>Formations</b>.",
            "Sur la carte <b>Formation Démo — Examens en ligne</b>, cliquer le bouton <b>Examens</b>.",
        ]),
    ], "La page <b>Examens</b> de la formation s'ouvre (adresse <code>/formateur/formations/…/examens</code>) avec la carte <b>Examen final — Démo</b>. Eric peut déplier <b>Voir les 2 question(s)</b> et voit le bouton <b>Nouvel examen</b> (ne pas cliquer pendant la campagne : un examen de plus changerait les compteurs d'admission). L'examen publié n'a ni <b>Modifier</b> ni <b>Publier</b>, comme pour tout le monde. Le serveur refuse l'écriture sur une formation qu'il n'anime pas. Le lien <b>Formations</b> en haut le ramène à la liste de ses formations.", "Se reconnecter ensuite avec Michael (code 2FA par e-mail) pour les tests d'admissions."),
    ("B7", "Admissions : examen non réussi affiché et bloquant", [
        (MICHAEL_NO_TFA, [
            "Menu <b>Certificats</b> → bouton <b>Admissions &amp; certificats</b> → sélectionner la formation <b>Formation Démo — Examens en ligne</b> puis la session du <b>18/12/2026 → 21/12/2026</b> → <b>Confirmer</b>.<br><span class=small>Autre chemin : menu <b>Sessions</b>, puis icône <b>Award</b> (infobulle « Admissions &amp; certificats ») sur la ligne de la session.</span>",
            "Lire les compteurs, les colonnes <b>Examens</b> et <b>Certificats</b> pour <b>Mvondo Jeanne</b> et <b>Ngo Amina</b>.",
        ]),
    ], "Compteurs : <b>Inscrits 2</b>, <b>Séances tenues 2</b>, <b>Admis 0</b>, <b>Certificats délivrés 0</b> ; <b>Délivrer les certificats (0)</b> désactivé. Les deux apprenantes : <b>2 / 2</b> présences, <b>100 %</b>, colonne Examens <b>0 / 1</b>, badge orange <b>Non réussi</b>, score <b>—</b>, statut <b>Non admis</b>. Colonne Certificats : les deux blocages <b>• Non admis par le formateur.</b> et <b>• Examen non réussi : Examen final — Démo</b>. Les deux cases <b>Admis</b> sont désactivées.", "L'examen publié suffit à afficher « Non réussi » tant qu'aucune tentative n'est réussie ; le certificat est bloqué par l'examen."),
    ("B8", "Tenter d'admettre sans réussite : refus serveur", [
        (MICHAEL_NO_TFA, [
            "Laisser le seuil <b>Présence minimale</b> à <code>70</code> et cliquer <b>Cocher ceux à 70 % et plus</b>.",
            "Attendu : toast <b>« 2 apprenant(s) coché(s) (≥ 70 %). Ajustez si besoin puis enregistrez. »</b> et les deux cases cochées (le critère de présence ne tient pas compte de l'examen).",
            "Cliquer <b>Enregistrer les admis</b>.",
            "Recharger ensuite la page pour repartir d'une sélection propre.",
        ]),
    ], "L'enregistrement est refusé : toast commençant par <b>« Admission refusée : »</b> et listant <b>Jeanne Mvondo : Examen non réussi : Examen final — Démo</b> et <b>Amina Ngo : Examen non réussi : Examen final — Démo</b>. Aucune admission n'est enregistrée : compteur <b>Admis 0</b>, statuts <b>Non admis</b>, colonne Certificats inchangée. Après rechargement, les cases sont décochées et à nouveau désactivées.", "Le critère de présence présélectionne, mais le serveur refuse l'admission tant que l'examen publié n'est pas réussi."),
])


# ---------------------------------------------------------------------------
section("C. Passage de l'examen par l'apprenante", "Troisième parcours : Jeanne passe l'examen, échoue une fois, reprend sa tentative après rechargement, puis réussit avec un score partiel. Les tests C se font dans l'ordre, avec le même examen publié en B5.", [
    ("C1", "L'examen publié apparaît dans l'espace apprenant", [
        (JEANNE, [
            "Sur le site client, menu <b>Mes examens</b>.",
        ]),
    ], "Page <b>Mes examens</b>, sous-titre « Passez les examens en ligne de vos formations et consultez vos résultats. » Une carte : formation <b>Formation Démo — Examens en ligne</b>, titre <b>Examen final — Démo</b>, badge <b>Non passé</b>, <b>Durée 15 min</b>, <b>Seuil de réussite 60 %</b>, <b>Tentatives 0 / 2</b>, <b>Meilleure note Non passé</b>, bouton <b>Commencer l’examen</b>.", "Si la carte n'apparaît pas, vérifier que B5 est fait puis recharger la page."),
    ("C2", "Tentative 1 : échec à 0 %", [
        (JEANNE, [
            "Cliquer <b>Commencer l’examen</b>.",
            "Vérifier l'écran de passage : titre <b>Examen final — Démo</b>, <b>Temps restant : 14:xx</b> (et badge <b>Temps restant 14:xx</b>), question 1 <b>Une seule réponse</b> / <b>2 pt</b>, question 2 <b>Plusieurs réponses possibles</b> / <b>1 pt</b>, bouton <b>Remettre l’examen</b>.",
            "Cocher Q1 <b>Douala</b> (mauvaise réponse) et Q2 <b>Lyon</b> uniquement (mauvaise réponse).",
            "Cliquer <b>Remettre l’examen</b>.",
        ]),
    ], "Toast <b>« Examen corrigé. »</b>. Bloc <b>Résultat de l’examen</b> : <b>Score : 0 %</b>, badge <b>Échoué</b>. Carte de l'examen : badge <b>Échoué</b>, <b>Durée 15 min</b>, <b>Seuil 60 %</b>, <b>Tentatives 1 / 2</b>, <b>Meilleure note 0 %</b>, bouton <b>Commencer l’examen</b> actif.", ""),
    ("C3", "Tentative 2 : reprise après rechargement, minuteur conservé", [
        (JEANNE, [
            "Cliquer <b>Commencer l’examen</b> : la tentative 2 démarre. Noter le temps restant affiché (ex. 14:55).",
            "Cocher une réponse au hasard (ex. Q1 <b>Yaoundé</b>), puis recharger la page (F5) <b>sans remettre l'examen</b>.",
            "Attendu sur la liste : badge <b>Échoué</b>, <b>Tentatives 2 / 2</b>, <b>Meilleure note 0 %</b>, bouton <b>Reprendre l’examen</b> (une tentative ouverte compte dans les tentatives utilisées).",
            "Cliquer <b>Reprendre l’examen</b>.",
        ]),
    ], "L'écran de passage se rouvre avec le <b>temps restant qui a continué de s'écouler</b> (valeur inférieure à celle notée, pas de retour à 15:00). Les réponses cochées avant le rechargement ne sont pas conservées : seules les réponses remises sont enregistrées. La tentative ouverte peut être reprise jusqu'à sa remise ou son expiration.", "Comportement volontaire : le brouillon de réponses n'est pas sauvegardé avant la remise ; ne pas recharger en pleine tentative si vous voulez conserver vos coches."),
    ("C4", "Tentative 2 : une seule bonne réponse sur deux = 0 pt pour la question", [
        (JEANNE, [
            "Dans la tentative 2 reprise, cocher Q1 <b>Yaoundé</b> (bonne réponse, 2 pts).",
            "Pour Q2 <b>Choix multiples</b>, cocher <b>Douala uniquement</b> (ne pas cocher Yaoundé : la réponse est volontairement incomplète).",
            "Cliquer <b>Remettre l’examen</b>.",
        ]),
    ], "Toast <b>« Examen corrigé. »</b>. Bloc résultat : <b>Score : 66.67 %</b> et badge <b>Réussi</b>. Carte : badge <b>Réussi</b>, <b>Tentatives 2 / 2</b>, <b>Meilleure note 66.67 %</b>, bouton <b>Commencer l’examen</b> désactivé. Calcul attendu : Q1 = 2/2 pts, Q2 = 0/1 pt car réponse multiple incomplète (barème tout-ou-rien), soit 2/3 = <b>66,67 %</b> ≥ seuil 60 %.", "Ne cochez pas aussi Yaoundé en Q2 : vous obtiendriez 100 % et ne testeriez pas le cas partiel. Pour rejouer le test, refaire <code>reset</code> + <code>seed_examens.sh</code>."),
    ("C5", "Tentatives épuisées", [
        (JEANNE, [
            "Vérifier que le bouton <b>Commencer l’examen</b> est bien désactivé et que la carte reste <b>Réussi</b> avec <b>2 / 2</b> tentatives et <b>Meilleure note 66.67 %</b>.",
            "Recharger la page : l'état est conservé.",
        ]),
    ], "Aucune nouvelle tentative n'est possible. Règle serveur associée : démarrer une tentative au-delà du maximum renvoie 422 « Vous avez utilisé toutes les tentatives autorisées pour cet examen. »", ""),
    ("C6", "Minuteur et remise automatique à 00:00", [
        (terminal_who("Base jetable uniquement : à faire en dernier, après D, E et F, ou après un <code>reset</code> + <code>seed_examens.sh</code>."), [
            "Se connecter en Michael sur la plateforme, aller dans <b>Examens</b> de la formation et créer un examen séparé : titre <code>Test minuteur</code>, durée <code>1</code> minute, score de réussite <code>50</code>, tentative maximale <code>1</code>, une question à choix unique à 1 pt avec une bonne réponse. Enregistrer puis <b>Publier</b>.",
            "Sur le site client en Jeanne, menu <b>Mes examens</b> : la carte <b>Test minuteur</b> propose <b>Commencer l’examen</b>. La lancer et ne cocher aucune réponse.",
            "Attendre que le compte à rebours atteigne <b>00:00</b> (environ 1 minute) sans cliquer.",
        ]),
    ], "À 00:00, la remise se déclenche automatiquement : toast de correction puis bloc résultat <b>Score : 0 %</b> (aucune réponse cochée) et badge <b>Échoué</b> ; la carte passe à <b>Tentatives 1 / 1</b> et le bouton est désactivé. Variante à tester en Amina (qui n'a pas encore passé <b>Test minuteur</b>) : cocher la bonne réponse puis laisser le compteur atteindre 00:00 → la réponse est corrigée normalement (<b>100 %</b>, <b>Réussi</b>) grâce à la tolérance de 30 s du serveur. Si vous ouvrez une tentative puis la laissez expirer, une tentative ultérieure la clôture à 0 % (« Vous avez utilisé toutes les tentatives… » si le maximum est atteint).", "Optionnel : l'examen de démo dure 15 min, d'où cet examen séparé. Sur la base de démo, cela ajoute un 2e examen publié : à ne pas faire avant B7/D (les compteurs et colonnes Examens changeraient)."),
])


# ---------------------------------------------------------------------------
section("D. Admissions et certificats après réussite", "Quatrième parcours : Jeanne a réussi (C4), Amina n'a aucune tentative. On admet uniquement Jeanne, on délivre son certificat, puis on vérifie qu'Amina reste bloquée. Se connecter en Michael sur la plateforme.", [
    ("D1", "Statuts d'admission après la réussite de Jeanne", [
        (MICHAEL_NO_TFA, [
            "Ouvrir <b>Certificats</b> → <b>Admissions &amp; certificats</b> → formation <b>Formation Démo — Examens en ligne</b> → session du <b>18/12/2026 → 21/12/2026</b> → <b>Confirmer</b> (ou recharger la page si déjà ouverte).",
        ]),
    ], "Compteurs : <b>Inscrits 2</b>, <b>Séances tenues 2</b>, <b>Admis 0</b>, <b>Certificats délivrés 0</b> ; <b>Délivrer les certificats (0)</b> désactivé. <b>Mvondo Jeanne</b> : case Admis active (décochée), <b>2 / 2</b>, <b>100 %</b>, examens <b>1 / 1</b>, badge <b>Réussi</b>, score <b>67 %</b> (arrondi d'affichage de 66,67 %), statut <b>Non admis</b>, certificats : <b>• Non admis par le formateur.</b> uniquement (le blocage examen a disparu). <b>Ngo Amina</b> : case désactivée, <b>2 / 2</b>, <b>100 %</b>, examens <b>0 / 1</b>, <b>Non réussi</b>, score <b>—</b>, statut <b>Non admis</b>, certificats : <b>• Non admis par le formateur.</b> et <b>• Examen non réussi : Examen final — Démo</b>.", "Le score de la colonne Examens est arrondi à l'entier (67 %) alors que le résultat apprenant affiche 66.67 % : c'est le même résultat."),
    ("D2", "Admettre uniquement Jeanne", [
        (MICHAEL_NO_TFA, [
            "Laisser le seuil à <code>70</code> et cliquer <b>Cocher ceux à 70 % et plus</b> : les deux apprenantes sont cochées (toast « 2 apprenant(s) coché(s)… »).",
            "Décocher <b>Ngo Amina</b> pour ne garder que <b>Mvondo Jeanne</b>, puis cliquer <b>Enregistrer les admis</b>.",
        ]),
    ], "Toast <b>« Admissions enregistrées : 1 admis. »</b> ; compteur <b>Admis 1</b>. <b>Mvondo Jeanne</b> : case cochée, statut <b>Admis · critère</b>, colonne Certificats <b>Prêt : certificat délivrable</b> ; bouton <b>Délivrer les certificats (1)</b> actif ; <b>Certificats délivrés 0</b>. <b>Ngo Amina</b> reste <b>Non admis</b>, case désactivée, avec ses deux blocages ; son certificat n'est pas délivrable.", "Le mode « critère » est enregistré car Jeanne satisfait le seuil de présence saisi (100 % ≥ 70 %) et a réussi l'examen. La case d'Amina redevient désactivée dès qu'elle est décochée."),
    ("D3", "Délivrer le certificat de Jeanne", [
        (MICHAEL_NO_TFA, [
            "Cliquer <b>Délivrer les certificats (1)</b>.",
            "Cliquer sur la référence du certificat de Jeanne dans la colonne Certificats (ouvre le PDF dans un nouvel onglet).",
            "Revenir à l'onglet Admissions : les boutons <b>Télécharger tous (PDF)</b> et <b>Imprimer (A4)</b> sont actifs. Cliquer <b>Télécharger tous (PDF)</b>.",
        ]),
            (JEANNE, [
            "Sur le site client (session de Jeanne), ouvrir le menu <b>Notifications</b>.",
        ]),
    ], "Toast <b>« 1 certificat(s) délivré(s). »</b> ; compteur <b>Certificats délivrés 1</b> ; bouton <b>Délivrer les certificats (0)</b> désactivé. La colonne Certificats de Jeanne affiche un lien <b>PEK-2026-…</b> (référence unique, format <code>PEK-2026-xxxxx</code>) à la place de « Prêt », sa case Admis est cochée et désactivée. Le PDF individuel et le PDF « Télécharger tous » contiennent le certificat de Jeanne sur <b>1 page</b> (nom, formation, période 18/12/2026 → 21/12/2026, référence). Amina reste inchangée (aucun certificat). Côté Jeanne : notification non lue <b>Votre certificat est délivré</b>, texte <b>Certificat PEK-2026-… pour la formation « Formation Démo — Examens en ligne », valable jusqu'au …</b> (3 ans), et lien <b>Voir le certificat</b> qui ouvre la vérification publique (STATUT : VALIDE). Amina n'a pas cette notification.", "Le PDF « Télécharger tous » est nommé <code>certificats-Formation-Démo-—-Examens-en-ligne.pdf</code> (espaces remplacés par des tirets) ; un certificat par page."),
    ("D4", "Vérifier le certificat sur le site public", [
        (terminal_who("Navigateur, sans compte nécessaire :"), [
            "Ouvrir <a href=\"http://localhost:5176\">localhost:5176</a> → lien <b>Vérifier un certificat</b>, saisir <code>Jeanne Mvondo</code> ou la référence <code>PEK-2026-…</code>, puis <b>Authentifier</b> (ou ouvrir directement <code>/verifier-certificat/&lt;référence&gt;</code>).",
        ]),
    ], "La page <b>Vérification de certificat</b> affiche <b>PEKEGNO ACADEMY — VÉRIFICATION DE DOCUMENT</b>, <b>STATUT : VALIDE</b>, <b>Nom complet : Jeanne Mvondo</b>, <b>Formation : Formation Démo — Examens en ligne</b>, <b>Période : 18/12/2026 → 21/12/2026</b>, la référence, la date d'émission du jour (et une date d'expiration à 3 ans), <b>Site / Campus : Douala</b>.", "La vérification publique reste accessible dans tous les modes du site client (complet, apprenant seul, certificats seuls)."),
    ("D5", "Amina reste bloquée sans réussite", [
        (MICHAEL_NO_TFA, [
            "Revenir à la page <b>Admissions &amp; certificats</b> et vérifier la ligne de <b>Ngo Amina</b> (recharger si besoin la page après D3/D4).",
            "Facultatif : ouvrir une fenêtre privée sur <a href=\"http://localhost:5176\">localhost:5176</a>, se connecter en Amina → <b>Mes examens</b> : la carte <b>Examen final — Démo</b> est visible avec badge <b>Non passé</b>, <b>Tentatives 0 / 2</b>, <b>Meilleure note Non passé</b>, bouton <b>Commencer l’examen</b> (ne pas lancer de tentative si vous voulez garder la base pour la suite).",
        ]),
    ], "Amina : toujours <b>Non admis</b>, case désactivée, <b>0 / 1 Non réussi —</b>, colonne Certificats avec <b>• Non admis par le formateur.</b> et <b>• Examen non réussi : Examen final — Démo</b>, aucun certificat. Le certificat de Jeanne reste présent (son admission ne peut plus être retirée une fois le certificat délivré).", ""),
    ("D6", "Droits du formateur sur les admissions", [
        (ERIC, [
            "Se déconnecter de Michael, se connecter en Eric Tchinda (pas de 2FA), ouvrir le menu <b>Sessions</b> de son espace formateur → ligne <b>Formation Démo — Examens en ligne</b> → colonne <b>Actions</b> → lien <b>Admissions &amp; certificats</b> (il est le formateur de la session ; le même lien figure dans le tableau du <b>Tableau de bord</b>).",
        ]),
    ], "Eric peut consulter la page et voit les contrôles d'admission (<b>Cocher ceux à 70 % et plus</b>, <b>Enregistrer les admis</b>) car il est le formateur de la session. Le bouton <b>Délivrer les certificats</b> est absent (il n'a pas la permission <code>certificats.creer</code>). Les boutons <b>Télécharger tous (PDF)</b> et <b>Imprimer (A4)</b> sont présents et fonctionnent (il a le droit de consulter les certificats). Sa fiche apprenant (menu <b>Apprenants</b> → Jeanne) liste le certificat sans message « droits nécessaires » et affiche une progression de <b>100 % (2/2 séances)</b>. Les statuts et références sont identiques à ceux vus par Michael.", "Ne modifiez pas les cases ni n'enregistrez en Eric. Se reconnecter en Michael si vous poursuivez la campagne."),
])


# ---------------------------------------------------------------------------
section("E. Mode « espace apprenant seul »", "Dernier parcours, optionnel : le site client est réduit au portail apprenant, sans catalogue public, panier ni paiement. Ce mode ne modifie pas la base : il faut relancer le serveur Vite du site client avec une variable d'environnement. À faire en fin de campagne ou dans une fenêtre séparée.", [
    ("E1", "Accueil limité et pages publiques", [
        (terminal_who("Dans un terminal, remplacer le serveur site client (5176) par sa version « espace apprenant » :"), [
            "Arrêter le serveur Vite du site client : <code>pkill -f \"vite --port 5176\"</code> (ou <code>doc/recette/local.sh stop</code> puis relancer l'API seule si besoin).",
            "Lancer le mode apprenant sur le même port 5176 :<pre>cd frontend_client\nVITE_API_URL=http://localhost:8010/api VITE_LEARNER_SPACE_ONLY=true \\\n  npx vite --port 5176 --strictPort --host 127.0.0.1</pre>",
            "Laisser ce terminal ouvert (Ctrl+C pour arrêter). Ouvrir une fenêtre de navigation privée sur <a href=\"http://localhost:5176\">http://localhost:5176</a>.",
        ]),
    ], "L'adresse <code>/</code> redirige vers <code>/connexion</code>. L'en-tête public ne montre que : logo Pekegno, bouton de langue <b>FR</b>, lien <b>Vérifier un certificat</b>, et (si non connecté) <b>Connexion</b> et <b>Inscription</b>. Aucun lien <b>Panier</b>, aucun menu catalogue / formations / produits / packages. La page de connexion reste fonctionnelle (email, mot de passe, mot de passe oublié, lien S'inscrire).", "Le port 5176 est déjà utilisé par le site complet : arrêter l'ancien serveur Vite avant de lancer celui-ci, sinon Vite refuse le port (<code>--strictPort</code>)."),
    ("E2", "Compte apprenant sans retour au catalogue", [
        (JEANNE, [
            "Se connecter avec Jeanne Mvondo dans cette fenêtre privée.",
        ]),
    ], "Arrivée sur <code>/mon-compte</code> (tableau de bord). Le menu latéral contient Tableau de bord, Mes commandes, Mes factures, Mes formations, Ma fiche apprenant, Mes sessions, Mes examens, Mes prestations, Notifications, Mon profil. Le tableau de bord affiche la facture <b>FAC-DEMO-001</b>. Le bouton <b>Retour au catalogue</b> n'existe plus dans l'en-tête du compte. <b>Mes sessions</b> et <b>Mes examens</b> restent accessibles et affichent les données de la base (validations, examen, tentatives, résultats).", ""),
    ("E3", "Catalogue, panier et paiement inaccessibles", [
        (JEANNE, [
            "Connecté en Jeanne, saisir dans la barre d'adresse <code>http://localhost:5176/panier</code>, puis <code>http://localhost:5176/</code>, puis une adresse de produit ou de package (ex. <code>/produits/...</code>).",
            "Se déconnecter et refaire les mêmes adresses en invité.",
            "Tester le lien <b>Vérifier un certificat</b> en invité.",
        ]),
    ], "Connecté : toutes les adresses hors espace apprenant (panier, accueil, produits, packages, paiement) redirigent vers <b>/mon-compte</b>. En invité : elles redirigent vers <b>/connexion</b>. La vérification de certificat reste accessible sans connexion et fonctionne (D4).", "Pour revenir au site complet : Ctrl+C dans le terminal du serveur apprenant, puis <code>doc/recette/local.sh start</code> (le site complet redémarre sur 5176)."),
])


# ---------------------------------------------------------------------------
F_BRIGITTE = staff_who("michaelkengne7+cd@gmail.com", "Brigitte Ondoa", "Chef de département Academy", tfa=True)
F_PAUL = staff_who("kengnem070+v1@gmail.com", "Paul Mbida", "Commercial")
F_CAROLE = staff_who("mikeyken848+cpt@gmail.com", "Carole Ngo Bassa", "Comptable", tfa=True)

section("F. Droits par rôle (optionnel, lecture seule)", "Contrôles rapides avec les autres comptes du tableau des identifiants. Ne rien créer ni enregistrer : ces tests ne modifient pas la base et peuvent se faire à tout moment après B5.", [
    ("F1", "Chef de département : gestion complète des examens", [
        (F_BRIGITTE, [
            "Se connecter (code 2FA reçu par e-mail dans <code>michaelkengne7@gmail.com</code>).",
            "<b>Formations</b> → <b>Formation Démo — Examens en ligne</b> → <b>Examens</b>, puis revenir et ouvrir <b>Retours de session</b>.",
        ]),
    ], "Page Examens : bouton <b>Nouvel examen</b> présent (ne pas cliquer), examen <b>Examen final — Démo</b> badge <b>Publié</b> sans Modifier/Publier. Page Retours de session : mêmes chiffres que ceux vus par Michael.", "Même résultat attendu avec Alain Fotso (chef d'agence)."),
    ("F2", "Commercial : pas d'accès aux examens", [
        (F_PAUL, [
            "Se connecter (pas de 2FA), puis <b>Formations</b> → <b>Formation Démo — Examens en ligne</b>.",
            "Ouvrir <b>Retours de session</b>.",
            "Revenir sur la fiche, puis saisir à la main l'adresse de la fiche suivie de <code>/exams</code> dans la barre d'adresse.",
        ]),
    ], "Sur la fiche : bouton <b>Retours de session</b> présent, <b>aucun</b> bouton <b>Examens</b>. La page Retours de session s'affiche (lecture). Par l'adresse directe <code>/exams</code>, aucun examen ni aucune bonne réponse ne s'affiche : le serveur refuse l'accès.", "Les commerciaux et community managers sont en contact avec les apprenants : ils ne doivent jamais voir les bonnes réponses."),
    ("F3", "Comptable : aucun accès aux examens", [
        (F_CAROLE, [
            "Se connecter (code 2FA reçu par e-mail dans <code>mikeyken848@gmail.com</code>) et, si la fiche formation est accessible, l'ouvrir.",
        ]),
    ], "Ni bouton <b>Examens</b>, ni bouton <b>Retours de session</b> sur la fiche formation.", ""),
])


CSS = """
@page { size: A4; margin: 13mm 12mm 15mm; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9.4pt; color:#1f2937; line-height:1.38 }
h1 { font-size: 21pt; color:#0f3a8a; margin:0 0 2px }
h2 { font-size: 14pt; color:#0f3a8a; border-bottom:2px solid #00AEEF; padding-bottom:3px; margin:16px 0 8px; page-break-after: avoid }
h3 { font-size: 10.5pt; margin:0; color:#111827 }
.sub { color:#4b5563; font-size:9.5pt; margin-bottom:8px }
a { color:#0f5fbf; text-decoration:none }
.small { font-size:8.5pt; color:#6b7280 }
.box { border:1px solid #d1d5db; border-radius:8px; padding:9px 11px; margin:9px 0; background:#fff; page-break-inside: avoid }
.warn { background:#fff7ed; border-left:4px solid #f59e0b; padding:8px 11px; margin:8px 0; font-size:9pt; page-break-inside: avoid }
.danger { background:#fef2f2; border-left:4px solid #ef4444; padding:8px 11px; margin:8px 0; font-size:9pt; page-break-inside: avoid }
.info { background:#eff8ff; border-left:4px solid #00AEEF; padding:8px 11px; margin:8px 0; font-size:9pt; page-break-inside: avoid }
.test { border:1px solid #dbe3ef; border-radius:8px; padding:8px 10px; margin:9px 0; page-break-inside: avoid }
.test .head { display:flex; justify-content:space-between; align-items:baseline; gap:8px; margin-bottom:3px }
.id { display:inline-block; background:#0f3a8a; color:#fff; border-radius:4px; padding:0 6px; font-weight:bold; margin-right:6px }
.opt { background:#f59e0b; color:#fff; border-radius:3px; padding:0 5px; font-size:7.8pt; font-weight:bold; white-space:nowrap }
.who { background:#f3f4f6; border-radius:6px; padding:4px 7px; margin:6px 0 3px; font-size:8.8pt }
.tag { background:#00AEEF; color:#fff; border-radius:3px; padding:0 5px; font-size:7.8pt; margin-right:4px; font-weight:bold }
.ssh { background:#111827; color:#fff; border-radius:3px; padding:0 5px; font-size:7.8pt; margin-right:4px }
ol { margin:3px 0 3px 17px; padding:0 } li { margin:2px 0 }
.exp { margin-top:5px; background:#f0fdf4; border-radius:5px; padding:4px 7px; font-size:9pt }
.exp b.l { color:#047857 }
.note { margin-top:4px; font-size:8.6pt; color:#92400e }
.check { margin-top:6px; font-size:8.8pt; color:#374151; border-top:1px dashed #d1d5db; padding-top:4px }
.check span { display:inline-block; width:10px; height:10px; border:1.5px solid #6b7280; border-radius:2px; vertical-align:-1px; margin:0 3px 0 8px }
table { width:100%; border-collapse:collapse; font-size:8.7pt; margin:5px 0 8px }
th { background:#0f3a8a; color:#fff; text-align:left; padding:4px 5px; font-weight:bold }
td { border-bottom:1px solid #e5e7eb; padding:4px 5px; vertical-align:top }
tr { page-break-inside: avoid }
code { background:#f3f4f6; padding:0 3px; font-size:8.5pt; border-radius:2px }
pre { background:#111827; color:#e5e7eb; padding:7px 9px; border-radius:6px; font-size:8.2pt; white-space:pre-wrap; margin:5px 0; page-break-inside: avoid }
.blank { display:inline-block; border-bottom:1px solid #9ca3af; min-width:120px }
"""


def render():
    out = [f"<!doctype html><html lang=fr><head><meta charset=utf-8><title>Support de test — Espace apprenant, retours de session et examens</title><style>{CSS}</style></head><body>"]
    out.append("""<h1>Support de test — Espace apprenant, retours de session et examens en ligne</h1>
<div class=sub>Recette fonctionnelle locale · <b>22/12/2026</b> · branche <code>feat/espace-apprenant-examens</code> · formation <b>Formation Démo — Examens en ligne</b> (<code>DEMO-EXAM-001</code>)</div>
<div class=info><b>Comment utiliser ce support.</b> Chaque test indique avec quel compte se connecter, les actions pas à pas, le résultat attendu et une ligne OK / KO / remarque. Faire les sections dans l'ordre <b>A → B → C → D</b>, puis <b>E</b> et <b>F</b> (optionnels) et <b>C6</b> (optionnel, à la fin). Les tests d'une même section s'enchaînent sur le même jeu de données. En cas de KO, noter l'écran, l'action et l'écart entre attendu et obtenu (capture d'écran si possible).</div>
<table><tr><th>Application</th><th>Adresse locale</th><th>Usage</th></tr>
<tr><td>Plateforme (personnel)</td><td><a href="http://localhost:5175">http://localhost:5175</a></td><td>Michael (super-admin), Eric (formateur)</td></tr>
<tr><td>Site client (public + espace apprenant)</td><td><a href="http://localhost:5176">http://localhost:5176</a></td><td>Jeanne et Amina (apprenantes), vérification de certificat</td></tr>
<tr><td>API (interne)</td><td><code>http://localhost:8010/api</code></td><td>appelée par les deux interfaces</td></tr>
<tr><td>Base de recette</td><td><code>127.0.0.1:5440</code> (conteneur <code>pekegno-recette-pg</code>)</td><td>base jetable <code>pekegno_recette</code></td></tr></table>
<div class=box style="page-break-inside:auto"><b>Identifiants de connexion de tous les comptes de recette — mot de passe commun : <code>Pekegno@2026</code></b><br>
<span class=small>On se connecte avec l'<b>e-mail</b> (pas avec un nom d'utilisateur). Plateforme = <a href="http://localhost:5175">localhost:5175</a>, site client = <a href="http://localhost:5176">localhost:5176</a>. Les 14 comptes ci-dessous ont été vérifiés le 22/12/2026 sur la base de recette : tous acceptent <code>Pekegno@2026</code>. Les tests A à E utilisent surtout <b>Michael</b>, <b>Eric</b>, <b>Jeanne</b> et <b>Amina</b> ; les autres comptes servent à contrôler les droits (section F).</span>
""" + accounts_table() + """
<span class=small>Les adresses <code>+v1</code>, <code>+cl</code>, <code>+cl2</code>… sont des alias Gmail : elles arrivent dans la boîte principale (<code>kengnem070@gmail.com</code>, <code>michaelkengne7@gmail.com</code> ou <code>mikeyken848@gmail.com</code>). Les e-mails de la recette partent réellement vers ces boîtes (sauf si l'API est lancée avec <code>MAIL=log</code>).</span></div>
<div class=warn><b>Code 2FA (Michael, Mike, Daniel, Alain, Brigitte, Mikey, Carole).</b> L'API de recette envoie les e-mails pour de vrai (SMTP Gmail, expéditeur <code>mikeyken848@gmail.com</code>) : après « Se connecter », le code à 6 chiffres arrive dans la boîte Gmail principale du compte (regarder aussi dans <b>Spam</b> et <b>Promotions</b>). Le code expire vite : utiliser le <b>dernier</b> reçu.<br>Dépannage : si l'API a été relancée avec <code>MAIL=log</code>, aucun e-mail ne part ; le code se lit alors avec <code>doc/recette/local.sh mails &lt;e-mail du compte&gt;</code>. Pour revenir à l'envoi réel : <code>doc/recette/local.sh start</code> (sans <code>MAIL=log</code>). Toujours utiliser <b>localhost</b> dans le navigateur (pas 127.0.0.1).</div>""")

    out.append("""<h2>0. Préparation et jeu de données</h2>
<div class=info><b>État actuel.</b> La base de recette est déjà initialisée avec le jeu de données ci-dessous et l'application est lancée (5175, 5176, 8010). Aucune commande n'est nécessaire pour commencer : ouvrir <a href="http://localhost:5175">localhost:5175</a> et se connecter en Michael.</div>
<div class=box><b>Pour rejouer la campagne depuis zéro</b> (à ne pas faire pendant la campagne) : dans le dossier du projet,
<pre>doc/recette/local.sh reset\ndoc/recette/local.sh start\ndoc/recette/seed_examens.sh</pre>
<code>reset</code> recrée la base de démonstration et les 13 comptes ; <code>seed_examens.sh</code> ajoute la formation de test, la session, les deux apprenantes, les présences et les factures. Le script est <b>idempotent</b> : relancé sur une base déjà semée, il affiche « Données déjà présentes » et ne duplique rien. Si l'application tourne déjà, <code>start</code> ne relance pas les serveurs sur les ports occupés.</div>
<div class=danger><b>Attention au reset.</b> <code>doc/recette/local.sh reset</code> efface vos examens, tentatives, validations de session, admissions et certificats et régénère les identifiants internes. Ne l'utilisez qu'entre deux campagnes complètes. Les chemins de navigation de ce support n'utilisent que des noms (formation, session, comptes), jamais d'identifiants.</div>
<div class=box><b>Jeu de données « examens »</b><table>
<tr><th>Élément</th><th>Valeur attendue</th></tr>
<tr><td>Formation</td><td><b>Formation Démo — Examens en ligne</b> · code <code>DEMO-EXAM-001</code> · agence Agence Principale Douala · publique et active · prix 50 000 FCFA</td></tr>
<tr><td>Session</td><td>Formation du <b>18/12/2026 au 21/12/2026</b> (affichée 10:00–18:00) · statut <b>Terminée</b> · formatrice <b>Eric Tchinda</b> · <b>2 séances tenues</b> (18 et 20 déc.)</td></tr>
<tr><td>Apprenantes inscrites</td><td><b>Jeanne Mvondo</b> (CL-00001) et <b>Amina Ngo</b> (CL-00002), toutes deux <b>2 / 2 présences</b> (100 %)</td></tr>
<tr><td>Factures</td><td><b>FAC-DEMO-001</b> (Jeanne) et <b>FAC-DEMO-002</b> (Amina) : 50 000 FCFA, <b>validées et soldées</b></td></tr>
<tr><td>État initial</td><td>Aucun examen, aucune tentative, aucune validation de session, aucun admis, aucun certificat pour ces deux apprenantes. La liste générale <b>Certificats</b> peut contenir un certificat de démonstration préexistant (<code>CERT-TEST-0001</code>) : il ne concerne pas cette session et n'entre pas dans ses compteurs.</td></tr></table></div>
<div class=box><b>Repères de navigation</b>
<ul>
<li><b>Plateforme (5175)</b> : en haut, vérifier Pays <b>Cameroun</b>, Agence <b>Agence Principale Douala</b>, Département <b>Academy Douala</b>. Examens et retours : menu <b>Formations</b> → carte <b>Formation Démo — Examens en ligne</b> → boutons <b>Examens</b> / <b>Retours de session</b>. Admissions : menu <b>Certificats</b> → bouton <b>Admissions &amp; certificats</b> → choisir la formation puis la session → <b>Confirmer</b> (ou menu <b>Sessions</b> → icône Award sur la session).</li>
<li><b>Site client (5176)</b> : se connecter en Jeanne ou Amina → menu de gauche <b>Mes sessions</b> / <b>Mes examens</b> (dans l'en-tête, cliquer sur le nom ou aller sur <code>/mon-compte</code>).</li>
<li><b>Changer de compte</b> : utiliser le bouton <b>Déconnexion</b> (plateforme : menu de l'avatar en haut à droite ; site client : bouton Déconnexion). Deux onglets (staff et client) peuvent rester ouverts en parallèle.</li>
</ul></div>
<div class=box><b>Comportements attendus à connaître avant de commencer</b>
<ul>
<li><b>QCM tout-ou-rien</b> : une question à choix multiples ne rapporte ses points que si toutes les bonnes réponses et seulement elles sont cochées ; une réponse partielle vaut 0 pour cette question.</li>
<li><b>Tentatives</b> : une tentative ouverte compte dans « Tentatives utilisées » (ex. 2 / 2 pendant la 2e tentative) ; le rechargement de la page ne réinitialise pas le minuteur mais ne conserve pas les réponses non remises.</li>
<li><b>Date limite</b> : le serveur accepte encore une remise pendant <b>30 secondes</b> après 00:00 (latence de la remise automatique) ; au-delà, la tentative est clôturée à 0 %.</li>
<li><b>Examen publié</b> : seul un brouillon est modifiable ; il n'existe pas de suppression d'examen dans l'interface ; un brouillon est invisible côté apprenant.</li>
<li><b>Admission</b> : les boutons de critère de présence présélectionnent selon la présence uniquement ; le serveur refuse l'admission si un examen publié n'est pas réussi. Un certificat délivré ne peut plus être retiré par un changement d'admission.</li>
</ul></div>""")

    for title, intro, tests in SECTIONS:
        out.append(f"<h2>{title}</h2>")
        if intro:
            out.append(f"<div class=sub>{intro}</div>")
        for tid, ttitle, steps, expected, note in tests:
            opt = ' <span class="opt">OPTIONNEL</span>' if tid == "C6" else ""
            out.append(f'<div class="test"><div class="head"><h3><span class="id">{tid}</span>{ttitle}{opt}</h3></div>')
            for who, items in steps:
                out.append(who)
                out.append("<ol>" + "".join(f"<li>{s}</li>" for s in items) + "</ol>")
            if expected:
                out.append(f'<div class=exp><b class=l>Attendu :</b> {expected}</div>')
            if note:
                out.append(f'<div class=note>{note}</div>')
            out.append('<div class=check>Résultat :<span></span>OK<span></span>KO &nbsp; Remarque : ………………………………………………………………</div></div>')

    out.append("""<h2>Récapitulatif de couverture</h2>
<table><tr><th>Fonctionnalité testée</th><th>Tests</th><th>Point clé attendu</th></tr>
<tr><td>Validation d'une session par l'apprenante</td><td>A1</td><td>Observation ≥ 10 caractères, note 1–5, validation persistante et non modifiable</td></tr>
<tr><td>Synthèse des retours côté équipe</td><td>A2, A3</td><td>Compteurs, moyenne agrégée (4.5 / 5), liste des non-validées, observations</td></tr>
<tr><td>Création, relecture et modification d'un examen</td><td>B1, B2, B3</td><td>Brouillon, 2 questions, bonnes réponses, validation des champs, modification persistante</td></tr>
<tr><td>Publication et visibilité apprenant</td><td>B4, B5, C1</td><td>Brouillon invisible ; publié visible avec durée, seuil, tentatives, meilleure note</td></tr>
<tr><td>Droits liés aux examens et admissions</td><td>B6, D6</td><td>Formateur : crée et publie les examens de ses formations ; peut admettre ; consulte les certificats sans les délivrer</td></tr>
<tr><td>Critère de réussite bloquant l'admission</td><td>B7, B8, D1, D2, D5</td><td>Non réussi = admission refusée serveur ; réussite = admission possible ; Amina reste bloquée</td></tr>
<tr><td>Passage d'un examen QCM en ligne</td><td>C1–C5</td><td>Échec 0 %, reprise avec minuteur conservé, barème tout-ou-rien 66.67 %, tentatives épuisées</td></tr>
<tr><td>Minuteur et remise automatique</td><td>C6 (optionnel)</td><td>Remise automatique à 00:00, score 0 %, tentative consommée</td></tr>
<tr><td>Admission et délivrance du certificat</td><td>D2, D3</td><td>Admis · critère, Prêt → PEK-2026-…, PDF 1 page, téléchargement global</td></tr>
<tr><td>Vérification publique du certificat</td><td>D4</td><td>STATUT : VALIDE, identité, formation, période, référence</td></tr>
<tr><td>Mode « espace apprenant seul »</td><td>E1–E3</td><td>Pas de catalogue/panier/paiement, accès compte, redirections, vérification publique conservée</td></tr>
<tr><td>Droits par rôle</td><td>F1–F3 (optionnel)</td><td>Chef de département gère les examens ; commercial en lecture seule ; comptable sans accès</td></tr>
</table>
<div class=note><b>Ordre conseillé :</b> A → B → C → D → E → F, puis C6 en dernier (ou après un reset + seed). <b>Ne pas faire C6 avant B7/D</b> : l'examen supplémentaire resterait publié et modifierait le nombre d'examens affiché en admissions.</div>
<h2>Journal des anomalies</h2>
<table><tr><th style="width:8%">Test</th><th style="width:35%">Action / écran</th><th style="width:27%">Attendu</th><th style="width:30%">Obtenu (capture / remarque)</th></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr></table>""")
    out.append("</body></html>")
    return "\n".join(out)


if __name__ == "__main__":
    here = os.path.dirname(os.path.abspath(__file__))
    path = os.path.join(here, "support-test-espace-apprenant-examens-2026-12-22.html")
    open(path, "w", encoding="utf-8").write(render())
    print(path)
