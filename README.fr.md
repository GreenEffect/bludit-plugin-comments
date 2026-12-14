<p align="center"><img src="assets/logo.svg" alt="Logo de Bludit Plugin Comments" width="200"></p>

# Bludit Plugin Comments

[English](README.md) | **Français**

![Version](https://img.shields.io/badge/version-1.4.1-blue)
![Bludit](https://img.shields.io/badge/Bludit-3.x-5b32a3)
![Licence](https://img.shields.io/badge/licence-CC%20BY--SA%204.0-lightgrey)

Un système de commentaires auto-hébergé pour [Bludit](https://www.bludit.com) 3.x. Les commentaires sont stockés dans des fichiers JSON : ni base de données ni service tiers. Il comprend la modération, l'anti-spam ALTCHA, la protection CSRF et des notifications par e-mail.

![Formulaire de commentaire sur une page](screenshot.png)

## Fonctionnalités

**Sur le site**

- Formulaire avec nom, commentaire et adresse e-mail facultative pour être prévenu des réponses.
- Markdown léger : `**gras**`, `*italique*`, `` `code` ``, `[lien](https://…)`.
- Anti-spam ALTCHA par preuve de travail (aucun captcha à résoudre). Les défis expirent et ne servent qu'une fois.
- Protection CSRF, limitation par adresse IP, longueur minimale et maximale des commentaires.
- Pagination, ordre d'affichage (plus récents ou plus anciens en premier) et format de date configurable.
- Interface en anglais, français, tchèque et allemand, selon la langue du site.

**Dans l'administration**

- Onglet Modération : publier ou supprimer des commentaires, supprimer tous les commentaires en attente, vider une page.
- Onglet Pages : activer ou désactiver les commentaires par page, rechercher une page, activer ou désactiver d'un coup toutes les pages filtrées.
- Activation par page aussi disponible dans l'éditeur de page (onglet *Personnalisé*).
- Nombre de commentaires en attente dans la barre latérale.
- Nombre d'éléments par page réglable dans les deux onglets.
- Vérification facultative des mises à jour (une fois par jour).

![Onglet Modération](assets/screenshots/moderation.png)

![Onglet Pages](assets/screenshots/pages.png)

**Notifications par e-mail (facultatives, SMTP)**

- L'administrateur est prévenu de chaque nouveau commentaire, en attente ou publié.
- Les auteurs qui l'ont demandé sont prévenus des nouvelles réponses sur la page. Chaque e-mail contient un lien de désabonnement signé et les en-têtes `List-Unsubscribe` (désabonnement en un clic).
- Test de la connexion SMTP depuis les réglages. Les échecs d'envoi sont écrits dans le journal d'erreurs PHP, sans l'adresse du destinataire.

## Prérequis

- Bludit 3.x
- PHP 7.4 ou plus récent (testé avec PHP 8.3). L'extension `mbstring` est conseillée mais pas obligatoire.
- Un compte SMTP, seulement pour les notifications par e-mail.

## Installation

1. Téléchargez la [dernière version](https://github.com/GreenEffect/bludit-plugin-comments/releases) et décompressez-la dans `bl-plugins/bl-plugin-comments/`.
2. Dans l'administration Bludit, allez dans **Paramètres → Plugins** et activez **Plugin Comments**.
3. Ouvrez les réglages du plugin, puis activez les commentaires sur les pages de votre choix (onglet **Pages** ou éditeur de page).

Le bloc de commentaires est ajouté en fin de page par le hook `pageEnd`. Si votre thème n'appelle pas ce hook, le bloc est ajouté à la fin du corps de la page (`siteBodyEnd`).

## Réglages

| Réglage | Défaut | Description |
|---|---|---|
| Modération avant publication | Activé | Les nouveaux commentaires restent masqués tant que vous ne les publiez pas. |
| Commentaires activés par défaut | Désactivé | État des nouvelles pages et des pages dont les commentaires n'ont jamais été activés ni désactivés. Les pages statiques ne sont pas concernées. |
| Longueur minimale / maximale du commentaire | 10 / 1000 | Nombre de caractères autorisés. |
| Délai entre deux commentaires (secondes) | 300 | Temps de blocage par adresse IP. `0` le désactive. |
| Commentaires affichés par page | 10 | Pagination sur le site. |
| Ordre d'affichage des commentaires | Plus récents en premier | Ou plus anciens en premier. |
| Format de la date des commentaires | *(vide)* | Syntaxe PHP [`date()`](https://www.php.net/manual/fr/datetime.format.php), noms de mois et de jours traduits, par exemple `j. n. Y H:i`. Vide : format par défaut (`29/04/2026 à 11h51`). |
| Éléments par page dans l'administration | 10 | 5, 10, 20, 50 ou 100, pour les onglets Modération et Pages. |
| Algorithme anti-spam Altcha | SHA-256 | SHA-256, SHA-384 ou SHA-512. |
| Réglages SMTP | Désactivé | Hôte, port, chiffrement (aucun, TLS, SSL), authentification, expéditeur. La plupart des fournisseurs exigent que l'expéditeur soit l'adresse du compte SMTP. |
| E-mail de l'administrateur à prévenir | *(vide)* | Reçoit un e-mail à chaque nouveau commentaire. Vide : désactivé. |
| Vérifier les mises à jour | Désactivé | Affiche un avis dans les réglages quand une nouvelle version est disponible. |

## Stockage des données

Le plugin utilise deux dossiers dans `bl-content/databases/` :

- `plugins/bl-plugin-comments/db.php` : les réglages du plugin, gérés par Bludit comme pour tout plugin.
- `bl-plugin-comments/` : les commentaires (un dossier par page), les réglages par page, les limitations par IP, les défis ALTCHA déjà utilisés et le cache de vérification des mises à jour.

Les données sont volontairement gardées hors de l'espace de travail du plugin : Bludit le supprime quand un plugin est désactivé, et les commentaires seraient perdus. Incluez ce dossier dans vos sauvegardes.

## Limites connues

- **Caches de pages complètes** (Cachy, cache de l'hébergeur, reverse proxy, CDN) : une page en cache contient le jeton de sécurité du formulaire du premier visiteur, et les commentaires des visiteurs suivants sont refusés. Excluez du cache les pages qui ont des commentaires (avec Cachy : le réglage `cache_exclude`).
- Les nouveaux commentaires apparaissent après rechargement de la page : le formulaire n'est pas envoyé en arrière-plan (AJAX).

## Mise à jour

Remplacez les fichiers du plugin par ceux de la nouvelle version. Vos commentaires et réglages sont conservés, car ils sont stockés hors du dossier du plugin. Consultez le [journal des modifications](CHANGELOG.fr.md) pour les notes de chaque version.

## Contribuer

Les signalements de bugs, traductions et pull requests sont les bienvenus. Lisez d'abord le [guide de contribution](CONTRIBUTING.md) (en anglais). Pour signaler une faille de sécurité, suivez la [politique de sécurité](SECURITY.md) et n'ouvrez pas d'issue publique.

## Usage de l'IA

- Le logo du projet a été créé avec ChatGPT.
- Un audit de sécurité du code a été réalisé avec Claude. Les corrections qui en découlent ont été relues et testées par le mainteneur.

## Licence

[Creative Commons Attribution - Partage dans les mêmes conditions 4.0 International](LICENSE). Le widget [ALTCHA](https://altcha.org) inclus (`js/vendor/altcha.min.js`) est distribué sous sa propre licence MIT.

## Mainteneur

[Green Effect](https://www.green-effect.fr) · contact@green-effect.fr
