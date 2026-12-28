# Module Auth API

## Contrats du 28 décembre 2026

Les réponses JSON d’Auth, y compris les erreurs, portent `Cache-Control: no-store`.
Les PNG publics de `getAvatar` conservent leur cache et leur URL versionnée.
Une connexion réussie remet l’identifiant uniquement dans le cookie protégé
`sid`. Le JSON de connexion et de reprise confirme le succès sans identifiant.
Le client appelle ensuite `GET me` avec les cookies pour lire le profil.
Une session déjà active garde son échéance.

Pour changer d’adresse, fournir le mot de passe actuel dans le corps JSON de
`PUT requestEmailUpdate`. Un mot de passe absent donne un statut 400 et un mot
de passe incorrect donne 403. Aucun envoi n’a lieu avant validation. Si la
notification à l’ancienne adresse échoue, la demande de confirmation ne part
pas. Si l’un des deux envois échoue, le lien est annulé et le statut vaut 503.

En cas d’échec de la vérification après inscription, le compte reste en attente
et la réponse 503 invite à retenter la connexion pour recevoir un rappel.
La récupération du mot de passe donne le même message et le même statut 200
que le compte existe ou non, y compris si l’envoi échoue. Dans ce cas, le
nouveau lien est invalidé. Chaque échec de messagerie produit une ligne
`Auth mail delivery failed`, sans adresse ni diagnostic SMTP.

Sous gel de maintenance, livrer d’abord le socle PHP qui expose
`ProjectAccessService::hasUserColumn()`, puis Auth et l’API Hub avec
ShinedeRelease. Publier ensuite les clients compatibles avec le mot de passe
obligatoire et l’annuaire paginé. Aucune migration ni nouvelle configuration.
Pour le retour, restaurer le socle avec les consommateurs concernés avant
réouverture et conserver un ensemble cohérent de clients et d’API.

Sur copie isolée, lancer aussi `php tests/account-actions.php`. Cette suite
exécute les contrôleurs avec SQLite en mémoire et une messagerie simulée,
y compris les refus et les échecs partiels. La suite PostgreSQL vérifie
la pagination, les filtres, les rôles et les deux versions du catalogue.

## Migration du 27 décembre 2026

Pour une nouvelle installation PostgreSQL 18 dédiée, appliquer sql/000_empty.pgsql.sql dans une base vide. Il crée le schéma socle, les tables Auth, le catalogue de droits et son journal. Ne jamais le rejouer sur une copie migrée. Avant toute nouvelle API sur une base existante, appliquer uniquement sql/003_access_history.pgsql.sql ou sql/003_access_history.mysql.sql selon le moteur. Accorder SELECT et INSERT sur core_access_history à Auth et réserver UPDATE et DELETE au propriétaire de la table.

Pour créer le premier compte sur une base vide, exécuter `php scripts/first-admin.php pseudo email` depuis une machine d’administration avec la configuration PostgreSQL. Fournir sur l’entrée standard un mot de passe de 12 à 72 octets provenant d’un gestionnaire de secrets. Le script refuse les arguments contenant le mot de passe et la saisie directe en console. Il verrouille users pendant la création et refuse toute base contenant déjà un compte. Le premier utilisateur est vérifié, reçoit le rôle core.super_admin et une entrée de journal. Ne pas déployer les scripts CLI sur le site web.

Les services partagent le même PDO sélectionné par ShinedeDatabase::connect('auth', $_ENV). En HTTP, `/run/secrets/shinede/auth.json` est obligatoire. Toute configuration absente ou invalide interrompt la connexion. Les anciennes variables MySQL ne servent jamais de secours. En CLI hors montage, l’amorçage et les tests utilisent une configuration PostgreSQL explicite. L’image PHP doit inclure PDO PostgreSQL. Déployer le socle PHP et le journal avant la nouvelle API, puis les clients qui envoient le JSON DELETE. La vérification de session commune refuse les comptes bloqués et les sessions expirées. Les opérations des autres services ne prolongent plus la session.

Les actions de modification des droits enregistrent auteur, cible, projet et états avant/après dans la même transaction. En cas d’échec du journal, les droits restent inchangés. Le journal ne reconstitue pas les décisions antérieures à cette version. GET listCoreAccessHistory renvoie 50 entrées au plus et un curseur next à passer dans before. Les actions listCoreAccessHistory et updateUserRole nécessitent un super-admin.

Exécuter `php tests/wake-permissions.php`, `php -d extension=pdo_sqlite tests/dependencies.php` puis `./tests/postgres.ps1` sous PowerShell 7.4 ou supérieur avec PostgreSQL 18 et PHP 8.5 dans le PATH. Ce dernier crée un serveur temporaire sur la boucle locale avec données fictives, identifiants éphémères et arrêt automatique. Il contrôle aussi le CRUD des annonces lorsque App-ShinedeHub-API est disponible.


API centrale d'authentification, utilisateurs, sessions et administration des
droits de l'ecosysteme Shinede.

### Tests PostgreSQL des cinq API

Depuis une copie isolée du dépôt Auth avec les dépendances Composer installées et les dépôts voisins, utiliser le fichier de structure sans données de la migration.

```powershell
.\tests\postgres.ps1 -PostgresDDL "P:\DEV\Docker\Stacks\postgresql\shinede-20261227\structure.sql"
```

La suite démarre un serveur local jetable, choisit un port disponible et exécute les contrôles Auth et Hub. L’option `-PostgresDDL` ajoute une base éphémère pour les services Box, Wake et Corelink. Les fichiers Box restent dans le dossier de test. Les commandes sont inscrites dans la base fictive, sans agent. Le serveur s’arrête et le dossier est supprimé en fin de test. Aucun serveur MySQL n’est requis. Ces tests emploient le propriétaire des bases temporaires. Tester séparément les profils applicatifs restreints avant une mise en production.

## Role

`Module-Auth-API` est le proprietaire du projet integre `auth`.

Il porte:

- inscription, verification e-mail, login, logout et session cookie `sid`;
- sessions utilisateurs partagees par les APIs PHP de l'ecosysteme;
- profils utilisateur, avatars et flux e-mail/mot de passe;
- moderation de comptes (`is_banned`, motif, date, admin auteur);
- endpoints admin utilisateurs;
- endpoints super-admin pour administrer le modele de droits centralise
  `core_*`;
- snapshot `project_access` consomme par les frontends.

Ce repo est extrait de l'ancien monorepo `Legacy-Shinederu-API`. Les endpoints
historiques restent routes par `action` en `camelCase`.

## Repo et deploiement

- Source DEV: `P:\DEV\GitHub\Module-Auth-API`
- Runtime PROD: `P:\PROD\API\auth`
- Endpoint public: `https://api.shinederu.ch/auth/`
- Code projet stable: `auth`
- Branche normale: `main`
- Remote: `https://github.com/Shinederu/Module-Auth-API.git`

Le nom du repo ne remplace jamais le contrat runtime. L'URL publique et le
dossier PROD restent bases sur le code `auth`.

## Structure du repo

- `index.php`: routeur HTTP unique.
- `controllers/`: orchestration des endpoints.
- `services/`: acces DB, sessions, profils, e-mails, tokens et permissions.
- `middlewares/`: validation de session et CORS historique.
- `config/`: configuration lue depuis `.env`.
- `utils/`: helpers requete, reponse JSON et sanitization.
- `sql/`: migrations DB utiles a la reprise, non deployees par defaut.
- `.env.example`: exemple sans secret.
- `README.md` et `AGENTS.md`: documentation source uniquement.

## Endpoints

Base:

```text
https://api.shinederu.ch/auth/
```

Les requêtes `POST` et `PUT` acceptent un corps JSON ou un formulaire, sauf
`sessionActivity` qui exige du JSON.
Les requetes `GET` et `DELETE` lisent aussi `action` depuis la query string ou
la requete selon le cas.

Reponse succes:

```json
{
  "success": true,
  "data": {}
}
```

Reponse erreur:

```json
{
  "success": false,
  "error": "Message lisible"
}
```

Codes HTTP attendus:

- `400`: entree invalide;
- `401`: non authentifie, session absente ou expiree;
- `403`: authentifie mais interdit, compte bloque ou protection super-admin;
- `404`: action ou ressource inexistante;
- `409`: conflit fonctionnel, par exemple utilisateur/e-mail deja pris;
- `500`: erreur serveur.

### Actions publiques

| Methode | Action | Role |
| --- | --- | --- |
| `POST` | `register` | Cree un compte non verifie et envoie l'e-mail de verification. |
| `POST` | `verifyEmail` | Valide un compte via token e-mail. |
| `POST` | `revokeRegister` | Annule une inscription non verifiee via token. |
| `POST` | `login` | Cree une session `sid` si les identifiants et l'e-mail sont valides. |
| `POST` | `sessionActivity` | Prolonge la session du navigateur après une interaction. Renvoie `data.active` à `false` si le renouvellement est refusé. |
| `POST` | `requestPasswordReset` | Envoie un lien de reset si le compte existe. |
| `PUT` | `resetPassword` | Change le mot de passe via token et supprime les sessions. |
| `POST` | `confirmEmailUpdate` | Confirme le changement d'e-mail via token. |
| `POST` | `revokeEmailUpdate` | Annule le changement d'e-mail via token. |
| `GET` | `getAvatar` | Retourne l'avatar PNG stocke pour `user_id`. |

Parametres principaux:

- `register`: `username`, `email`, `password`, `password_confirm`.
- `verifyEmail`, `revokeRegister`, `confirmEmailUpdate`, `revokeEmailUpdate`:
  `token`.
- `login`: `username` (pseudo ou e-mail), `password`.
- `requestPasswordReset`: `email`.
- `resetPassword`: `token`, `password`, `passwordConfirm`.
- `getAvatar`: `user_id`, optionnellement `v` pour le cache navigateur.

### Actions authentifiees

Ces actions necessitent un cookie `sid` valide.

| Methode | Action | Role |
| --- | --- | --- |
| `GET` | `me` | Retourne l'utilisateur courant et son `project_access`. |
| `POST` | `logout` | Supprime la session courante. |
| `POST` | `logoutAll` | Supprime toutes les sessions de l'utilisateur courant. |
| `PUT` | `requestEmailUpdate` | Vérifie le mot de passe actuel et lance la double notification. |
| `POST` | `updateProfile` | Change le pseudo de l'utilisateur courant. |
| `POST` | `updateAvatar` | Remplace l'avatar de l'utilisateur courant. |
| `DELETE` | `deleteAccount` | Supprime le compte apres verification du mot de passe. |

Parametres principaux:

- `requestEmailUpdate` exige `email` et `password` dans le corps de la requête.
- `updateProfile`: `username`.
- `updateAvatar`: `image_base64` ou fichier upload `file`.
- `deleteAccount`: `password`.

### Actions admin Auth

Ces actions necessitent la permission stable `auth.users.manage`.

| Methode | Action | Role |
| --- | --- | --- |
| `GET` | `listUsers` | Liste les utilisateurs avec metadata admin et `project_access`. |
| `POST` | `listUsers` | Renvoie une page et les statistiques de l’annuaire. |
| `PUT` | `updateUserRole` | Super-admin uniquement. Synchronise le role historique `admin/user` et `core.super_admin`. |
| `PUT` | `updateUserAdmin` | Modifie pseudo, blocage et/ou mot de passe d'un utilisateur gere. |
| `POST` | `updateUserAvatarAdmin` | Remplace l'avatar d'un utilisateur gere. |

Parametres principaux:

- `updateUserRole`: `userId`, `role` (`admin` ou `user`) ou `is_admin`.
- `updateUserAdmin`: `userId`/`user_id`/`id`, `username`, `is_banned`,
  `ban_reason`, `password` ou `new_password`, `passwordConfirm`,
  `password_confirm` ou `new_password_confirm`.
- `updateUserAvatarAdmin`: `userId`/`user_id`/`id`, `image_base64` ou `file`.

Le client envoie la recherche dans le corps JSON afin de la garder hors des URL.

```json
{"action":"listUsers","limit":50,"offset":0,"search":"","filter":"all"}
```

Les valeurs ci-dessus sont les valeurs par défaut. La limite va de 1 à 100,
le décalage commence à 0. La recherche littérale, insensible à la casse, porte
sur le pseudo, le courriel, l’identifiant précédé de `#` et les rôles actifs.
Elle accepte au plus 255 caractères. Les filtres sont `all`, `verified`,
`pending`, `blocked` et `admin`. L’ordre est décroissant par date de création
puis par identifiant. `data.users` contient les comptes de la page.
`data.total` dénombre les résultats filtrés. `data.limit` et `data.offset`
rappellent la page. Les champs `stats.total`, `stats.verified`, `stats.blocked`
et `stats.admins` restent globaux. `stats.latest` contient `id`, `username`
et `created_at` du dernier inscrit ou vaut `null` si la table est vide.
Le GET historique conserve la liste complète et le format `data.users`.

Regles importantes pour `updateUserAdmin`:

- Un admin ne peut pas bloquer son propre compte.
- Un mot de passe admin doit faire au moins 8 caracteres et etre confirme.
- Quand un admin change le mot de passe d'un autre utilisateur, les sessions de
  l'utilisateur cible sont supprimees.
- Le mot de passe d'un super-admin ne peut etre modifie que par lui-meme ou par
  un autre super-admin.

### Actions super-admin Core

Ces actions necessitent `core.super_admin`.

| Methode | Action | Role |
| --- | --- | --- |
| `GET` | `listCoreAccess` | Retourne projets, roles, permissions, utilisateurs et assignations. |
| `PUT` | `saveCoreProject` | Cree ou met a jour un projet `core_projects`. |
| `PUT` | `saveCoreRole` | Cree ou met a jour un role `core_project_roles`. |
| `PUT` | `saveCorePermission` | Cree ou met a jour une permission `core_project_permissions`. |
| `PUT` | `setCoreRolePermissions` | Remplace les permissions d'un role. |
| `PUT` | `setCoreUserProjectRoles` | Remplace les roles d'un utilisateur pour un projet. |

Parametres principaux:

- `saveCoreProject`: `id`, `code`, `name`, `description`, `is_active`.
- `saveCoreRole`: `id`, `project_id`, `role_key`, `label`, `description`,
  `sort_order`, `is_active`.
- `saveCorePermission`: `id`, `project_id`, `permission_key`, `label`,
  `description`, `is_active`.
- `setCoreRolePermissions`: `role_id`, `permission_ids`.
- `setCoreUserProjectRoles`: `user_id`, `project_code`, `role_keys`.

`GET ?action=listCoreAccess&compact=1` fournit les listes `projects`, `roles`,
`permissions` et `users`. Chaque utilisateur conserve ses `project_roles`.
Le format compact évite la liste séparée `assignments` et les copies de
`roles` et `permissions` dans les projets. Le format complet reste disponible
par défaut. Les deux formats partagent une seule lecture des affectations.

Protections:

- Le projet `core` ne peut pas etre desactive.
- Les codes `arcadia` et `corelink` sont reserves a l'historique et a la
  passerelle technique Wake: ils ne peuvent pas etre actives comme projets
  utilisateur, pas plus que leurs roles ou permissions.
- Les assignations historiques `arcadia`/`corelink` sont conservees, mais
  l'API refuse d'en ajouter de nouvelles. Une liste de roles vide reste acceptee
  pour retirer une ancienne assignation.
- Le role `core.super_admin` ne peut pas etre desactive.
- Un super-admin ne peut pas retirer son propre role `core.super_admin`.
- Les permissions assignees a un role doivent appartenir au meme projet.

## Authentification et permissions

Source d'auth commune:

- Cookie session: `sid`
- Domaine cookie attendu: `.shinederu.ch`
- Session: `auth_sessions`
- Utilisateur central: `users`

### Sept jours d’inactivité

La connexion crée une session pour 168 heures. Les cinq sites partagent le
cookie `sid` dans un même navigateur. L’activité sur l’un d’eux renouvelle
uniquement cette session. Les autres navigateurs et appareils conservent leur
propre échéance. Les sessions invitées de MelodyQuest sont indépendantes.

Après une interaction de l’utilisateur, le client envoie à `/auth/` un `POST`
avec les cookies du navigateur, le type `application/json` et le corps suivant.

```json
{"action":"sessionActivity"}
```

L’API exige le cookie `sid` et l’en-tête `Origin` d’un des sites HTTPS
`shinederu.ch`, `box.shinederu.ch`, `wake.shinederu.ch`, `melodyquest.shinederu.ch`
ou `test-melodyquest.shinederu.ch`. Les identifiants historiques transmis par
en-tête ou par le cookie `session_id` ne permettent pas ce renouvellement.
Nginx conserve la gestion CORS.

L’API répond en HTTP 200 avec `{"success":true,"data":{"active":true}}` si
la session est encore valide et le compte actif. Une seule instruction SQL
vérifie ces conditions et fixe `expires_at` à 168 heures après l’activité.
La réponse réémet le même cookie pour cette durée sur `.shinederu.ch`, chemin
`/`, avec `Secure`, `HttpOnly` et `SameSite=Lax`. En cas de refus, y compris
pour une session absente, expirée ou révoquée, le même corps contient
`"active":false` et aucun cookie n’est émis. Une requête tardive ne recrée
jamais une session supprimée.

`AuthMiddleware` contrôle la session et le blocage du compte en lecture seule
pour l’échéance. L’appel à `me`, les contrôles automatiques des sites et le
retour « déjà connecté » de `login` la laissent inchangée. Les clients ne
doivent pas envoyer `sessionActivity` sur minuterie sans interaction, lors
d’une actualisation automatique ou à réception d’un événement Mercure.

Pour la livraison, publier l’API avant les clients. Aucune migration SQL ni
modification des droits n’est nécessaire. Les sessions existantes gardent leur
échéance jusqu’au premier renouvellement accepté. En test isolé, vérifier
qu’une interaction sur un deuxième site repousse l’échéance du premier et
qu’un onglet laissé ouvert sans interaction ne la repousse pas.

### Permissions

Les permissions applicatives passent par `Module-ShinedeCore-PHP`:

```php
hasPermission($userId, 'auth', 'users.manage')
```

Permissions stables utilisees par Auth:

- `auth.users.manage`
- `core.super_admin`

`users.role = 'admin'` et `users.is_admin` restent des fallbacks de transition.
Le modele durable est `core_*`. Les endpoints de role synchronisent autant que
possible le fallback historique et `core.super_admin`.

## Payload `project_access`

`GET action=me` et les endpoints admin utilisateurs exposent un snapshot
`project_access` pour aider les frontends a afficher ou masquer les vues.

Forme generale:

```json
{
  "is_global_admin": false,
  "roles": {
    "core": [],
    "auth": []
  },
  "permissions": {
    "auth": {
      "users_manage": false
    }
  }
}
```

Permissions actuellement projetees:

- `auth.users.manage` -> `permissions.auth.users_manage`
- `main.announcements.manage` -> `permissions.main.announcements_manage`
- `melodyquest.catalog.manage` -> `permissions.melodyquest.catalog_manage`
- `box.files.manage` -> `permissions.box.files_manage`
- au moins une permission active `wake.devices.<id>.wake`, ou super-admin ->
  `permissions.wake.devices_wake`
- `wake.devices.shutdown` -> `permissions.wake.devices_shutdown`
- `wake.devices.manage` -> `permissions.wake.devices_manage`
- `wake.users.manage` -> `permissions.wake.users_manage`

Le snapshot liste uniquement les produits actifs `core`, `auth`, `main`,
`melodyquest`, `box` et `wake`. `arcadia` est archive et `corelink` est la
passerelle technique de l'agent Wake; aucun des deux n'est projete comme produit
utilisateur.

Depuis le 2026-10-06, `devices_wake` est un indicateur agrege: il ne donne
jamais acces a toutes les machines. Seules les cles exactes
`devices.<id positif de 1 a 4294967295>.wake` sont prises en compte;
`devices.wake` historique
ne compte plus. Les anciens acces ne sont pas repris automatiquement. Les
autres flags et le bypass global restent inchanges. Wake filtre lui-meme les
machines et les commandes; Auth ne lit pas les tables metier `wake_*`.
La méthode `ProjectAccessService::getAccessSnapshots()` lit les droits de l’annuaire en une requête PostgreSQL après vérification de la colonne facultative. Elle ne conserve aucune décision entre deux appels. Le profil individuel et l’annuaire utilisent la même projection des six projets. Le contrôle du compte après validation de session ne lit que le blocage. La route `me` ne charge plus le condensat du mot de passe.

Déployer le module PHP commun avant Auth et Wake pendant le même gel de maintenance. Restaurer ensemble ces trois composants en cas de retour. Le panneau domaine existant `/permissions`
liste automatiquement les nouvelles permissions et les roles `device_<id>`.

Test isole du snapshot, sans bootstrap runtime, `.env`, reseau ni DB reelle:

```powershell
php tests/wake-permissions.php
```

Ce test charge la declaration reelle de `AuthService`, sans ses includes de
production, puis injecte un faux service d'acces. Il couvre refus du droit
global historique, cles invalides, acces par ID, flags voisins et super-admin.

## Base de donnees

Schema partage: `ShinedeCore`.

Tables lues/ecrites par Auth:

- `users`
- `auth_sessions`
- `auth_password_reset_tokens`
- `auth_email_verification_tokens`
- `core_projects`
- `core_project_roles`
- `core_project_permissions`
- `core_project_role_permissions`
- `core_user_project_roles`

Champs `users` attendus par le code:

- `id`
- `username`
- `email`
- `password_hash`
- `avatar_url`
- `avatar_image`
- `role`
- `email_verified`
- `created_at`

Champs optionnels geres si presents:

- `is_admin`
- `is_banned`
- `banned_at`
- `banned_by_user_id`
- `ban_reason`

Migrations versionnees:

- `sql/001_auth_prefix_tables.sql`: migration historique de `sessions`,
  `password_reset_tokens` et `email_verification_tokens` vers le prefixe
  `auth_*`. Cette migration n'est pas idempotente et sert de reference
  historique.
- `sql/002_user_account_moderation.sql`: ajout idempotent des champs de
  moderation utilisateur et de l'index `idx_users_is_banned`.

Regles DB:

- Changements non destructifs autorises si necessaires et documentes.
- Preferer une migration SQL idempotente pour tout changement significatif.
- Ne jamais supprimer de donnees sans demande explicite.
- Ne pas modifier les tables metier d'un autre projet depuis Auth.

## Dossiers runtime et fichiers partages

Runtime attendu dans `P:\PROD\API\auth`:

- `index.php`
- `config/`
- `controllers/`
- `middlewares/`
- `services/`
- `utils/`
- `.env` runtime deja present en PROD
- `vendor/` si installe en PROD

Fichiers source a ne pas deployer:

- `.git`
- `.github`
- `.env.example`
- `.gitignore`
- `README.md`
- `AGENTS.md`
- `sql/` sauf demande de reprise/migration explicite
- caches, logs, tests, brouillons, scripts de dev

Les avatars utilisateurs sont stockes dans `users.avatar_image` et servis via
`GET action=getAvatar`. Il n'existe pas de dossier de stockage persistant propre
a Auth.

## Temps reel et evenements

Auth ne publie aucun evenement Mercure et ne consomme aucun flux temps reel
actuellement.

Les frontends doivent resynchroniser par HTTP:

- `GET action=me` pour la session courante;
- `GET action=listUsers` pour l'administration utilisateurs;
- `GET action=listCoreAccess` pour l'administration des permissions.

Si Auth publie un jour des evenements, utiliser des topics conformes au contrat:

```text
https://api.shinederu.ch/auth/topics/<resource>
```

Mercure ne doit pas devenir un bus de commandes. Les commandes restent des
appels HTTP Auth ou Core.

## Dependances inter-projets

Versions verrouillees le 2026-09-25 dans `composer.lock`: Medoo 2.6.0,
PHPMailer 7.1.1, phpdotenv 5.7.0, result-type 1.2.0, phpoption 1.10.0,
polyfill-ctype/php80 1.37.0 et polyfill-mbstring 1.38.2. Le minimum PHP
8.1 est conserve dans la resolution Composer; checks locaux sous PHP 8.4.
PHPMailer 7 rend les helpers de langue statiques: aucun consommateur Auth ou
MelodyQuest ne les surcharge. Aucun changement de contrat HTTP ni de schema DB.
Ce vendor sert aussi aux APIs voisines, notamment MelodyQuest; toute mise a
jour doit etre testee avant son remplacement. Ne pas lancer Composer en PROD.

Dependances runtime:

- `P:\PROD\API\core` via `Module-ShinedeCore-PHP` pour
  `services/ProjectAccessService.php`.
- PostgreSQL `ShinedeCore`, schéma `socle`, rôle `prod_api_auth`.
- SMTP configure par `.env`.
- PHP-FPM avec extensions PHP compatibles Medoo, PHPMailer, Dotenv et GD pour
  la normalisation d'avatars.

Dependances fonctionnelles:

- `App-ShinedeHub`: dashboard admin utilisateurs et permissions.
- `Module-Auth-Core`: client TypeScript framework-agnostic.
- `Module-Auth-React`: bindings React.

Les autres projets peuvent valider les sessions via `auth_sessions` et `users`
selon le contrat workspace, mais ne doivent pas modifier les tables privees Auth
comme mecanisme d'integration.

## Configuration

Les champs `DB_*` proviennent du fichier privé `auth.json` en production. Conserver le `.env` pour les autres réglages, dont SMTP.
Ne jamais les copier dans Git, PROD public, documentation publique ou reponse
utilisateur.

Variables attendues:

| Variable | Role |
| --- | --- |
| `BASE_API` | URL publique de base pour construire les URLs d'avatar. |
| `ALLOWED_MIME` | Liste CSV des types images acceptes. |
| `SESSION_DURATION_HOURS` | Durée commune du cookie et de la session en base, 168 heures pour sept jours d’inactivité. |
| `DB_TYPE` | Pilote PDO `pgsql`. |
| `DB_HOST` | Hôte PostgreSQL. |
| `DB_PORT` | Port PostgreSQL, 5432 par défaut. |
| `DB_NAME` | Base `ShinedeCore` en production. |
| `DB_USER` | Utilisateur DB Auth. |
| `DB_PASS` | Mot de passe DB Auth. |
| `SMTP_HOST` | Hote SMTP. |
| `SMTP_AUTH` | Active l'auth SMTP. |
| `SMTP_USER` | Utilisateur SMTP. |
| `SMTP_PASS` | Mot de passe SMTP. |
| `SMTP_PORT` | Port SMTP. |
| `SMTP_SECURE` | `starttls`, `smtps`, `ssl`, `tls` ou vide. |
| `SMTP_FROM` | Adresse expediteur. |
| `SMTP_NAME` | Nom expediteur. |

`.env.example` contient uniquement des valeurs factices.

## Verifications

Lint PHP complet:

```powershell
Get-ChildItem P:\DEV\GitHub\Module-Auth-API -Recurse -Filter *.php |
  ? { $_.FullName -notmatch '\\vendor\\' } |
  % { php -l $_.FullName }
```

Validation Composer si disponible:

```powershell
$env:GIT_CONFIG_COUNT='1'
$env:GIT_CONFIG_KEY_0='safe.directory'
$env:GIT_CONFIG_VALUE_0='*'
composer validate --no-check-publish --working-dir='P:\DEV\GitHub\Module-Auth-API'
composer audit --no-dev
php -d extension=pdo_sqlite tests/dependencies.php
```

Controle Git:

```powershell
git -c safe.directory=* -C P:\DEV\GitHub\Module-Auth-API status --short --branch
```

Smoke tests manuels recommandes apres changement fonctionnel:

- login avec compte valide;
- `GET action=me`;
- logout;
- reset mot de passe;
- update profil/avatar;
- liste utilisateurs avec compte `auth.users.manage`;
- blocage/deblocage d'un compte de test;
- changement de mot de passe admin d'un compte de test;
- `GET action=listCoreAccess` avec super-admin.

## Deploiement

Workflow DEV:

```powershell
cd P:\DEV\GitHub\Module-Auth-API
git checkout main
git pull --rebase
# modifications
git status
git add <files>
git commit -m "Message clair"
git push origin main
```

Deploiement PROD runtime uniquement:

```powershell
$src='P:\DEV\GitHub\Module-Auth-API'
$dst='P:\PROD\API\auth'
Copy-Item -LiteralPath (Join-Path $src 'index.php') -Destination (Join-Path $dst 'index.php') -Force
foreach ($dir in @('config','controllers','middlewares','services','utils')) {
  Copy-Item -LiteralPath (Join-Path $src $dir '*') -Destination (Join-Path $dst $dir) -Recurse -Force
}
```

Preserver en PROD:

- `.env`
- `vendor/`
- logs ou fichiers generes si presents

Exception pour une mise a jour explicitement demandee des dependances:

1. Modifier les contraintes dans `composer.json`, puis lancer `composer update
   --no-dev --prefer-dist --no-interaction --no-scripts` en DEV. Versionner le
   `composer.lock`; pour reproduire une livraison utiliser `composer install
   --no-dev --prefer-dist --no-interaction --no-scripts`.
2. Executer les checks Composer, le lint et `tests/dependencies.php` (SQLite en
   memoire, configuration factice, aucun acces DB reel et aucun mail envoye).
3. Preparer un dossier neuf hors PROD avec
   `./scripts/build-vendor-runtime.ps1 -OutputDirectory P:\DEV\Temp\auth-vendor-<release>`.
   L'allowlist conserve PHP, stubs, langues PHPMailer, licences et metadata
   runtime Composer; elle exclut docs, tests, exemples et outils de paquets.
4. Commit/push avant livraison. Garder une copie de retour arriere de l'ancien
   `vendor` hors PROD, puis remplacer le dossier par l'artefact prepare, sans
   toucher `.env`, aux sources applicatives ou aux donnees. Verifier aussitot
   les endpoints Auth et consommateurs; restaurer l'ancien vendor si echec.

Les tests automatises couvrent la lecture Dotenv, les requetes Medoo usuelles,
le vrai SessionService et la preparation MIME de tous les modeles Auth. Ils ne
remplacent pas un test de livraison SMTP reelle ou de connexion multi-sites.

Ne pas synchroniser `README.md`, `AGENTS.md`, `.env.example`, `.gitignore` ou
`sql/` lors d'une simple mise a jour runtime.

Une modification documentaire seule ne demande pas de deploiement PROD.

## Logs et observabilite

L'API utilise les erreurs PHP/PHP-FPM et `error_log` pour les erreurs serveur.

Ne jamais logger:

- mot de passe;
- token de reset;
- token e-mail;
- cookie `sid`;
- secrets SMTP ou DB;
- JWT complet si un flux futur en ajoute.

Pour les futures integrations inter-projets, preferer ajouter un `trace_id` ou
`request_id` documente avant d'elargir la surface de logs.

## Securite

- `.env` et `vendor/` ne sont pas versionnes.
- Les tokens e-mail et reset sont secrets et doivent rester hors logs.
- Les comptes bloques ne doivent pas obtenir ni conserver de session active.
- Les suppressions de donnees sont interdites sans demande explicite, sauf les
  operations utilisateur deja exposees par les endpoints (`deleteAccount`,
  `revokeRegister`) et leurs comportements existants.
- CORS est gere principalement par Nginx; ne pas reactiver
  `CorsMiddleware::apply()` sans besoin documente.
- Les acces infra comme UniFi ne concernent pas ce repo Auth. Si un besoin
  apparait, le documenter et ouvrir le projet proprietaire explicitement.

## Limites connues

- Pas de framework de tests externe; `tests/dependencies.php` fournit les
  checks isoles de compatibilite des dependances.
- `sql/001_auth_prefix_tables.sql` est historique et non idempotente.
- Le snapshot `project_access` est explicite dans le code et doit etre mis a
  jour volontairement quand un nouveau projet doit apparaitre cote frontend.
- Certains commentaires/source historiques affichent des caracteres accentues
  mal encodes; ne pas melanger cette correction avec une tache fonctionnelle.
- `CorsMiddleware` existe encore comme heritage, mais n'est pas applique.

## Notes de reprise

- Lire aussi `P:\ECOSYSTEM.md` avant toute integration avec un autre projet.
- Respecter le perimetre strict: ne pas modifier un autre repo depuis Auth sans
  demande explicite.
- Si une correction semble necessaire dans `Module-ShinedeCore-PHP`,
  `Module-Auth-Core`, `Module-Auth-React`, `App-ShinedeHub` ou un projet
  consommateur, documenter le besoin et attendre que ce projet soit ouvert.
- Le panneau frontend principal est dans `App-ShinedeHub`.
- Les droits sont administres depuis Dashboard -> Permissions (`/permissions`).
- Le runtime PROD attendu reste `P:\PROD\API\auth`, meme si le repo s'appelle
  `Module-Auth-API`.
