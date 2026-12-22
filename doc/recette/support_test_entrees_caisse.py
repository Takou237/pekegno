# -*- coding: utf-8 -*-
"""
Génère le support de test du 22/12/2026 — circuit des entrées d'argent de la
caissière (HTML -> PDF via Chrome headless).
  python3 doc/recette/support_test_entrees_caisse.py
  google-chrome --headless --no-pdf-header-footer \
    --print-to-pdf=doc/SUPPORT_DE_TEST_ENTREES_CAISSE_2026-12-22.pdf \
    doc/recette/support-test-entrees-caisse-2026-12-22.html
"""
import os

PWD = "Pekegno@2026"
ADMIN = "http://localhost:5175"


def who(email, name, role, action="Se connecter"):
    inbox = email.split("@")[0].split("+")[0] + "@gmail.com"
    return (f'<div class="who"><span class="tag">{action} — plateforme</span> {role} · <b>{name}</b> — '
            f'<b>{email}</b> / <code>{PWD}</code> sur <a href="{ADMIN}">localhost:5175</a>'
            f' — code 2FA envoyé par e-mail (boîte <code>{inbox}</code>)</div>')


CAISSIERE = who("mikeyken848@gmail.com", "Mikey Ken", "Caissière (joue Sandrine)")
CHEF = who("michaelkengne7+ca@gmail.com", "Alain Fotso", "Chef d'agence Douala")
COMPTABLE = who("mikeyken848+cpt@gmail.com", "Carole Ngo Bassa", "Comptable")

ACCOUNTS = [
    ("Caissière (joue Sandrine)", "Mikey Ken", "mikeyken848@gmail.com",
     "Saisit, soumet et encaisse les entrées de l'Agence Principale Douala dans sa caisse C ; ne valide pas"),
    ("Chef d'agence Douala", "Alain Fotso", "michaelkengne7+ca@gmail.com",
     "Valide, rejette, rouvre, clôture et annule les entrées de son agence"),
    ("Comptable", "Carole Ngo Bassa", "mikeyken848+cpt@gmail.com",
     "Valide et encaisse ; saisit aussi les entrées de l'Administration d'un pays"),
]

SECTIONS = []


def section(title, intro, tests):
    SECTIONS.append((title, intro, tests))


section("A. Circuit complet d'une entrée", "Les tests A s'enchaînent sur la même entrée. Noter son numéro (ENT-…) à l'étape A1.", [
    ("A1", "La caissière saisit une entrée d'argent", [
        (CAISSIERE, [
            "Menu <b>Comptabilité</b>. Vérifier : bouton <b>Nouvelle transaction</b> en haut à droite, onglets <b>Écritures</b>, <b>Sorties à valider</b>, <b>Entrées à valider</b>, <b>Par produit</b>.",
            "Cliquer <b>Nouvelle transaction</b>. Saisir <b>Montant</b> = <code>25000</code> et <b>Libellé</b> = <code>Apport du gérant pour la caisse</code>, puis choisir <b>Type</b> = <b>Entrées</b>.",
            "La fenêtre <b>Nouvelle entrée</b> s'ouvre dans l'onglet <b>Entrées à valider</b> : agence <b>Agence Principale Douala</b> présélectionnée, montant <b>25000</b>, date du jour, note reprise du libellé.",
            "Choisir la <b>Catégorie</b> <code>Formations</code> (seules les catégories de recette sont proposées), <b>Remis par</b> = <code>M. Fotso (gérant)</code>, joindre une photo ou un PDF dans <b>Justificatif</b>, puis <b>Créer</b>.",
        ]),
    ], "Toast <b>« Entrée créée. »</b> ; une ligne <b>ENT-…</b> apparaît : date du jour, Agence Principale Douala, Formations, M. Fotso (gérant), statut <b>Brouillon</b>, lien <b>Voir</b> du justificatif, <b>25 000 FCFA</b> en vert, bouton <b>Soumettre</b>.", "La recette contient déjà <b>ENT-00001</b> (25 000 FCFA, encaissée) créée lors de la vérification du 22/12 : votre entrée prendra le numéro suivant."),
    ("A2", "La caissière soumet l'entrée", [
        (CAISSIERE, ["Sur la ligne de l'entrée, cliquer <b>Soumettre</b>."]),
    ], "Toast <b>« Entrée soumise. »</b> ; statut <b>Soumise</b>. La caissière ne voit ni <b>Valider</b> ni <b>Rejeter</b> : elle n'a pas le droit de valider.", ""),
    ("A3", "Le chef d'agence valide", [
        (CHEF, [
            "Ouvrir l'agence <b>Agence Principale Douala</b> → menu de gauche <b>Comptabilité</b> → onglet <b>Entrées à valider</b>.",
            "Sur l'entrée soumise, cliquer <b>Valider</b>.",
        ]),
    ], "Toast <b>« Entrée validée. »</b> ; statut <b>Validée</b>. La caisse n'a pas encore bougé : le solde de la caisse C est inchangé.", ""),
    ("A4", "La caissière encaisse dans sa caisse", [
        (CAISSIERE, [
            "Menu <b>Caisses du jour</b> : noter le <b>Solde théorique</b> de la caisse <b>C — Caisse Espèces</b>.",
            "Menu <b>Comptabilité</b> → onglet <b>Entrées à valider</b> → <b>Encaisser</b> sur l'entrée validée.",
            "Dans la fenêtre <b>Encaisser</b>, ouvrir la liste <b>Caisse d'encaissement</b>, puis <b>Confirmer</b>.",
        ]),
    ], "Seule la caisse <b>C · Caisse Espèces</b> est proposée (pas O, M ni B). Toast <b>« Entrée encaissée. »</b> ; statut <b>Encaissée</b>. <b>Caisses du jour</b> : le solde théorique de C a augmenté de <b>25 000 FCFA</b> (ligne Entrées). <b>Comptabilité → Écritures</b>, recherche <code>ENT-</code> : écriture de recette <b>Entrée ENT-… — Formations</b>, 25 000 FCFA, caisse C. Vue par le chef d'agence, cette écriture n'a ni crayon ni corbeille : elle se gère depuis l'entrée (le serveur refuse aussi : <b>« Cette écriture vient du circuit des entrées : modifiez l'entrée elle-même. »</b>).", "Vérifié le 22/12 sur ENT-00001 : caisse C de 450 000 à 475 000 FCFA."),
    ("A5", "Le chef clôture l'entrée", [
        (CHEF, ["Onglet <b>Entrées à valider</b> → <b>Clôturer</b> sur l'entrée encaissée."]),
    ], "Toast <b>« Entrée clôturée. »</b> ; statut <b>Clôturée</b> ; plus aucun bouton de circuit sur la ligne.", ""),
])

section("B. Contrôles du circuit", "Chaque test utilise une nouvelle petite entrée (5 000 FCFA, catégorie Conseil) saisie par la caissière comme en A1.", [
    ("B1", "Rejet puis réouverture", [
        (CAISSIERE, ["Saisir et <b>Soumettre</b> une entrée de <code>5000</code>."]),
        (CHEF, ["<b>Rejeter</b> l'entrée avec le motif <code>Montant à vérifier</code>.", "Cliquer <b>Rouvrir</b> sur l'entrée rejetée."]),
    ], "Après le rejet : statut <b>Rejetée</b>, le motif est visible dans le détail (icône œil). Après <b>Rouvrir</b> : statut <b>Brouillon</b>, la caissière peut la soumettre de nouveau.", ""),
    ("B2", "Pas d'encaissement sans justificatif", [
        (CAISSIERE, ["Saisir une entrée de <code>5000</code> <b>sans justificatif</b>, la soumettre."]),
        (CHEF, ["<b>Valider</b> l'entrée."]),
        (CAISSIERE, ["Cliquer <b>Encaisser</b>.", "Joindre une photo avec le lien <b>Joindre la photo</b> de la fenêtre, puis <b>Confirmer</b>."]),
    ], "Avant la photo : message rouge <b>« Justificatif manquant : joignez le reçu ou la pièce de l'entrée avant de l'encaisser. »</b> et bouton <b>Confirmer</b> désactivé. Après la photo : toast <b>« Justificatif enregistré. »</b>, <b>Confirmer</b> s'active, l'encaissement réussit.", ""),
    ("B3", "Le créateur ne valide pas sa propre entrée", [
        (CHEF, ["Onglet <b>Entrées à valider</b> → <b>Nouvelle entrée</b> : saisir <code>5000</code>, la <b>Soumettre</b>, puis cliquer <b>Valider</b>."]),
    ], "Refus : <b>« Vous avez créé cette entrée : elle doit être approuvée par une autre personne. »</b> ; l'entrée reste <b>Soumise</b>.", ""),
    ("B4", "Annulation d'une entrée encaissée", [
        (CHEF, ["Sur une entrée <b>Encaissée</b> (par exemple celle de B2), cliquer l'icône <b>Annuler l'entrée</b> puis confirmer."]),
    ], "Toast <b>« Entrée annulée. »</b> ; statut <b>Annulée</b>. <b>Caisses du jour</b> : le montant est ressorti de la caisse C. <b>Écritures</b> : l'écriture <b>Entrée ENT-…</b> a disparu.", "Si la caisse ne contient plus le montant (argent déjà dépensé), l'annulation est refusée : <b>« Solde insuffisant dans cette caisse pour annuler cette entrée. »</b>"),
])

section("C. Droits", "", [
    ("C1", "Le comptable valide et encaisse", [
        (COMPTABLE, ["Menu <b>Comptabilité</b> → onglet <b>Entrées à valider</b> ; ouvrir <b>Nouvelle entrée</b>."]),
    ], "L'onglet est visible ; les boutons <b>Valider</b> / <b>Rejeter</b> apparaissent sur les entrées soumises. Dans <b>Nouvelle entrée</b>, la liste propose aussi <b>Administration — Cameroun</b> (entrée sans agence, encaissée dans une caisse de l'Administration).", ""),
])


CSS = """
@page { size: A4; margin: 13mm 12mm 15mm; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9.4pt; color:#1f2937; line-height:1.38 }
h1 { font-size: 20pt; color:#0f3a8a; margin:0 0 2px }
h2 { font-size: 14pt; color:#0f3a8a; border-bottom:2px solid #00AEEF; padding-bottom:3px; margin:16px 0 8px; page-break-after: avoid }
h3 { font-size: 10.5pt; margin:0; color:#111827 }
.sub { color:#4b5563; font-size:9.5pt; margin-bottom:8px }
a { color:#0f5fbf; text-decoration:none }
.small { font-size:8.5pt; color:#6b7280 }
.box { border:1px solid #d1d5db; border-radius:8px; padding:9px 11px; margin:9px 0; background:#fff; page-break-inside: avoid }
.warn { background:#fff7ed; border-left:4px solid #f59e0b; padding:8px 11px; margin:8px 0; font-size:9pt; page-break-inside: avoid }
.info { background:#eff8ff; border-left:4px solid #00AEEF; padding:8px 11px; margin:8px 0; font-size:9pt; page-break-inside: avoid }
.test { border:1px solid #dbe3ef; border-radius:8px; padding:8px 10px; margin:9px 0; page-break-inside: avoid }
.id { display:inline-block; background:#0f3a8a; color:#fff; border-radius:4px; padding:0 6px; font-weight:bold; margin-right:6px }
.who { background:#f3f4f6; border-radius:6px; padding:4px 7px; margin:6px 0 3px; font-size:8.8pt }
.tag { background:#00AEEF; color:#fff; border-radius:3px; padding:0 5px; font-size:7.8pt; margin-right:4px; font-weight:bold }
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
"""


def render():
    out = [f"<!doctype html><html lang=fr><head><meta charset=utf-8><title>Support de test — Entrées d'argent de la caissière</title><style>{CSS}</style></head><body>"]
    rows = "".join(f"<tr><td>{r}<br><span class=small>{n}</span></td><td><b>{e}</b></td><td>{d}</td></tr>" for r, n, e, d in ACCOUNTS)
    out.append(f"""<h1>Support de test — Entrées d'argent de la caissière</h1>
<div class=sub>Recette fonctionnelle locale · <b>22/12/2026</b> · branche <code>feat/entrees-caisse</code> · Agence Principale Douala</div>
<div class=info><b>Contexte.</b> Depuis la décision du 12/11 (matrice caissier), la caissière n'avait plus le bouton <b>Nouvelle transaction</b> : elle ne pouvait plus enregistrer d'entrée d'argent, seulement des sorties. Les entrées hors facture (apport, remboursement reçu…) suivent désormais le même circuit que les sorties : <b>brouillon → soumise → validée par un chef → encaissée dans une caisse avec justificatif → clôturée</b>. La caisse n'est créditée qu'à l'encaissement.</div>
<div class=box><b>Comptes — mot de passe commun <code>{PWD}</code>, plateforme <a href="{ADMIN}">localhost:5175</a></b>
<table><tr><th style="width:24%">Rôle</th><th style="width:30%">E-mail</th><th>Droits sur les entrées</th></tr>{rows}</table></div>
<div class=warn><b>Code 2FA.</b> Après « Se connecter », le code à 6 chiffres arrive dans la boîte Gmail principale du compte (regarder aussi <b>Spam</b> et <b>Promotions</b>) ; utiliser le dernier reçu. Si l'API a été lancée avec <code>MAIL=log</code>, lire le code avec <code>doc/recette/local.sh mails &lt;e-mail&gt;</code>.</div>""")

    for title, intro, tests in SECTIONS:
        out.append(f"<h2>{title}</h2>")
        if intro:
            out.append(f"<div class=sub>{intro}</div>")
        for tid, ttitle, steps, expected, note in tests:
            out.append(f'<div class="test"><h3><span class="id">{tid}</span>{ttitle}</h3>')
            for account, items in steps:
                out.append(account)
                out.append("<ol>" + "".join(f"<li>{s}</li>" for s in items) + "</ol>")
            out.append(f'<div class=exp><b class=l>Attendu :</b> {expected}</div>')
            if note:
                out.append(f'<div class=note>{note}</div>')
            out.append('<div class=check>Résultat :<span></span>OK<span></span>KO &nbsp; Remarque : ………………………………………………………………</div></div>')

    out.append("""<h2>Mise en production</h2>
<div class=box>Deux migrations : table <code>incomes</code> et droits <code>entrees.*</code> (accordés automatiquement à chaque rôle qui a le droit <code>depenses.*</code> équivalent). Compatibles PostgreSQL 9.6 (aucune modification de colonne).
<pre>php artisan migrate --force
php artisan cache:clear</pre>
Le <code>cache:clear</code> est indispensable : la liste des rôles et des droits est mise en cache jusqu'à 1 h. Les utilisateurs déjà connectés doivent se reconnecter (ou recharger la page) pour voir l'onglet <b>Entrées à valider</b>.</div>
<h2>Journal des anomalies</h2>
<table><tr><th style="width:8%">Test</th><th style="width:35%">Action / écran</th><th style="width:27%">Attendu</th><th style="width:30%">Obtenu</th></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr></table>""")
    out.append("</body></html>")
    return "\n".join(out)


if __name__ == "__main__":
    here = os.path.dirname(os.path.abspath(__file__))
    path = os.path.join(here, "support-test-entrees-caisse-2026-12-22.html")
    open(path, "w", encoding="utf-8").write(render())
    print(path)
