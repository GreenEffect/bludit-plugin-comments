# Journal des modifications

[English](CHANGELOG.md) | **Français**

Toutes les évolutions notables de ce plugin sont documentées dans ce fichier.
Le format s'inspire de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet suit le [versionnage sémantique](https://semver.org/lang/fr/).

## [Non publié]

### Ajouté

- Réglage « Commentaires activés par défaut » : les nouvelles pages, et les pages dont les commentaires n'ont jamais été activés ni désactivés, le suivent. Les pages statiques ne sont pas concernées. Désactivé par défaut : les sites existants gardent leur comportement actuel.
- Traduction allemande, basée sur celle proposée par Toby Sutor (#11) et complétée avec les textes ajoutés depuis.

### Modifié

- La description du plugin dans `metadata.json` est désormais en anglais.

## [1.4.1] - 2026-12-14

### Sécurité

- Les réglages du plugin ne sont synchronisés qu'à l'enregistrement du formulaire de réglages, après les contrôles de rôle et CSRF de Bludit.
- Les actions d'administration (modération, activation par page, test SMTP) vérifient le rôle de l'utilisateur.
- Les défis ALTCHA expirent au bout de 20 minutes et ne servent qu'une fois (protection contre le rejeu).
- Les fichiers de données JSON sont verrouillés et écrits de façon atomique, pour que des requêtes simultanées ne puissent pas les corrompre.

### Ajouts

- Notification par e-mail de l'administrateur à chaque nouveau commentaire, en attente ou publié, avec un lien vers la page de modération.
- Lien de désabonnement dans les e-mails de notification (lien signé et page de confirmation), avec les en-têtes `List-Unsubscribe` et de désabonnement en un clic.
- Format de date configurable pour les commentaires sur le site (syntaxe PHP `date()`, noms de mois et de jours traduits).
- Réglage du nombre d'éléments par page dans les onglets Modération et Pages.
- Recherche de page dans les onglets Modération et Pages (titre ou adresse, sans tenir compte de la casse ni des accents).
- Activation ou désactivation des commentaires sur toutes les pages filtrées en une fois.
- Les échecs d'envoi des notifications sont écrits dans le journal d'erreurs PHP, sans l'adresse du destinataire.

### Modifications

- L'activation des commentaires dans l'éditeur de page est désormais un champ personnalisé Bludit (onglet *Personnalisé*), au lieu d'un panneau ajouté en JavaScript qui pouvait entrer en conflit avec d'autres plugins.
- Les pages de l'onglet Modération sont triées par commentaires en attente, puis par date de publication.
- Le CSS du bloc de commentaires s'adapte mieux aux thèmes (`width: auto`, marges ajustées). Quand le bloc est ajouté par `siteBodyEnd`, sa largeur est limitée et il est centré.
- Le test de connexion SMTP utilise le même code que l'envoi réel.
- Le réglage de l'e-mail expéditeur précise que la plupart des fournisseurs exigent l'adresse du compte SMTP.
- Les textes JavaScript de l'administration, le badge de la barre latérale, les exemples Markdown du formulaire et le widget ALTCHA sont désormais traduits.

### Corrections

- Les abonnés sont désormais prévenus des nouveaux commentaires quand la modération est désactivée (auparavant, seulement à l'approbation d'un commentaire).
- Les extraits des notifications ne coupent plus les caractères multi-octets, et l'auteur n'est plus prévenu de son propre commentaire.
- Les identifiant et mot de passe SMTP contenant des caractères spéciaux étaient échappés en HTML par Bludit à l'enregistrement.
- Les réglages pouvaient différer entre l'administration, le site et leur copie d'exécution.
- Les titres de page contenant des caractères non ASCII s'affichaient avec des `_` dans l'onglet Modération et dans les e-mails de notification.
- Les sauvegardes automatiques de pages sont exclues selon leur type et non plus selon leur titre, qui dépendait de la langue de Bludit.
- Traduction tchèque (accents manquants, coquille dans la description ALTCHA).

### Notes de mise à jour

- Aucune migration n'est nécessaire. Les nouveaux réglages prennent leur valeur par défaut.
- L'activation par page se trouve désormais dans l'onglet *Personnalisé* de l'éditeur de page. Les réglages existants sont conservés.

## [1.3.1] - 2026-04-28

### Sécurité

- Les actions AJAX de l'administration (modérer, supprimer, activation par page, test SMTP) sont protégées par un jeton CSRF.
- La redirection après l'envoi d'un commentaire est contrôlée, pour empêcher les redirections ouvertes via `page_url`.

### Corrections

- Les réglages d'exécution (`minCommentLength`, `maxCommentLength`, `requireApproval`) sont lus de façon cohérente pendant `init()`.
- Les derniers textes français en dur dans les vues sont traduits (badge publié, séparateur de date, info-bulle Markdown).

## 1.3.0 - 2026-04-28

### Ajouts

- Choix de l'algorithme ALTCHA dans les réglages (SHA-256, SHA-384, SHA-512).
- Ordre d'affichage des commentaires configurable (croissant ou décroissant).
- Notifications par e-mail des réponses aux commentaires (nécessite SMTP).
- Badge du nombre de commentaires en attente sur le lien de la barre latérale de l'administration.
- Avis facultatif dans les réglages quand une mise à jour est disponible.
- Traduction tchèque.

### Modifications

- La clé HMAC d'ALTCHA est stockée dans les réglages du plugin au lieu d'un fichier accessible par URL.

### Corrections

- Les chemins CSS et JS utilisent `$this->directoryName()`, pour que le plugin fonctionne quel que soit le nom de son dossier.
- Traduction des réglages de longueur minimale et maximale.
- L'aide des réglages indique désormais que le bouton d'enregistrement est en haut de la page.

## [1.2.1] - 2026-04-17

### Ajouts

- Couche de traduction : anglais par défaut, français quand la langue du site est le français.
- Les messages du site et de l'administration sont traduits, y compris les retours JavaScript.

### Corrections

- Les réglages `rateLimitSeconds` et `commentsPerPage` n'étaient pas appliqués à l'exécution.
- Erreur fatale sur les hébergements sans l'extension `mbstring`.
- Détection de la langue de Bludit.
- L'onglet Modération ne liste que les pages dont les commentaires sont activés.

## 1.2.0 - 2026-04-17

### Ajouts

- README bilingue, badges de version, `SECURITY.md` et `CONTRIBUTING.md`.
- Informations sur le mainteneur.

## 1.1.0 - 2026-04-17

### Ajouts

- Réglage `commentsPerPage` pour la pagination des commentaires sur le site.
- `README.md` et `LICENSE` CC BY-SA 4.0.

### Corrections

- Le formulaire d'administration était envoyé au changement d'onglet.
- La limitation n'utilisait pas la valeur de `rateLimitSeconds`. `0` la désactive désormais.

[Non publié]: https://github.com/GreenEffect/bludit-plugin-comments/compare/v1.4.1...dev
[1.4.1]: https://github.com/GreenEffect/bludit-plugin-comments/compare/v1.3.1...v1.4.1
[1.3.1]: https://github.com/GreenEffect/bludit-plugin-comments/compare/v1.2.1...v1.3.1
[1.2.1]: https://github.com/GreenEffect/bludit-plugin-comments/releases/tag/v1.2.1
