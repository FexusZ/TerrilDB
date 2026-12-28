# Serveur MCP

Adresse : `POST /mcp` (transport HTTP « streamable »), avec `Authorization: Bearer <jeton>`. C'est le même jeton que
pour l'API REST (voir `docs/api.md`) : il n'ouvre que les connexions choisies à sa création, expire (sauf choix contraire), et disparaît au
changement de mot de passe. Chaque requête est authentifiée par le jeton, session MCP ou non ; une session MCP est liée
au jeton qui l'a ouverte (un autre jeton ne peut pas la reprendre).

Seuls `POST` (messages JSON-RPC) et `DELETE` (fin de session) sont servis. Il n'y a pas de flux serveur ouvert (`GET`
répond 405) : PHP ne peut pas tenir une connexion entre deux requêtes, et le protocole prévoit que le serveur s'en
passe. Les noms d'hôte acceptés se règlent avec `TERRILDB_ALLOWED_HOSTS` (liste séparée par des virgules, `localhost`,
`127.0.0.1` et `[::1]` par défaut) : une requête dont l'en-tête `Host` n'y figure pas reçoit un 403.

## Outils

Les cinq premiers sont en lecture seule (`readOnlyHint`), sur les connexions du jeton uniquement. Les autres n'existent que pour
les jetons qui ont reçu le droit correspondant (un jeton ordinaire ne les voit pas).

| Outil | Arguments | Rôle |
| --- | --- | --- |
| `list_connections` | – | `id`, `name`, `engine` des connexions permises |
| `list_tables` | `connection` | tables et vues, nombre de lignes estimé |
| `describe_table` | `connection`, `table` | colonnes (types natifs), index, clés étrangères, définition d'une vue ; sur Vitess, `streams` (workflow et tables remplies) quand un flux Materialize / MoveTables lit la table |
| `run_query` | `connection`, `sql`, `maxRows?`, `timeoutMs?`, `format?`, `measure?` | UNE instruction de lecture ; toute écriture est refusée, même pour un jeton qui écrit ; sans le droit `export`, 500 lignes au plus (`truncated` si coupé) ; `timeoutMs` est borné par le délai du proxy moins 20 s (100 000 par défaut ; le schéma de l'outil dit la valeur du serveur) |
| `lint_query` | `connection`, `sql` | (droit `readSchema`, outil invisible sans lui) conseils sur le TEXTE d'une requête de lecture avant de l'exécuter (fonction ou calcul sur une colonne indexée, `LIKE '%x'`, colonne texte comparée à un nombre, `OR` entre colonnes, `DISTINCT` après jointure, grand `OFFSET`, `SELECT *`, `COUNT(*)` ou `ORDER BY RAND()` sur une grande table…) : `findings` (`rule`, `severity`, `message`, `suggestion`, `columns`), 50 au plus. Visible de tout jeton, rien n'est exécuté ni écrit ; seule la structure de la table visée est lue (voir docs/api.md, route `/lint`) |
| `list_migrations` | `connection` | (droit `diagnostic`, Vitess seulement, lecture seule) les migrations de DDL en ligne du keyspace : état, progression, table, instruction aux littéraux masqués, message d'erreur masqué, et pour chacune les actions possibles avec l'instruction `ALTER VITESS_MIGRATION '<uuid>' …` à envoyer par `prepare_statement` puis `execute_statement` (jeton qui écrit la structure) : aucun outil ne pilote une migration seul |
| `list_tablets` | `connection` | (droit `diagnostic`, Vitess seulement, lecture seule) les tablets que vtgate sait viser (alias, cellule, keyspace, shard, type, en service) et `skipped`, ceux qu'on a écartés avec la raison (type sans cible comme BACKUP, nom inhabituel, ligne illisible) ; l'alias se passe en paramètre `tablet` aux outils de supervision (`list_sessions`, `list_locks`, `list_accounts`, `connection_encryption`, `top_queries`, `list_variables`, `audit_config`, `get_replication`, `server_health`, `list_logs`), sans lequel un vtgate ne se lit pas |
| `list_sessions` | `connection` | (droit `diagnostic`, lecture seule) sessions en cours sur le serveur : utilisateur, base, état, durée, début de la requête (littéraux masqués par `?`, 200 caractères au plus ; nul avec `queryReason: redacted` si le texte ne peut pas être masqué sans risque) ; l'état dit si le compte de la base n'a pas le droit de les lire (voir docs/api.md, « Diagnostics ») |
| `list_variables` | `connection`, `search?`, `changedOnly?`, `limit?` | (droit `diagnostic`, lecture seule) variables de configuration : valeur, défaut quand le moteur le donne, écart au défaut, origine, redémarrage nécessaire ; la valeur d'un nom évoquant un secret n'est jamais donnée (`masked`) ; rien n'est modifié |
| `audit_config` | `connection` | (droit `diagnostic`, lecture seule) audit de la configuration du serveur (MySQL, MariaDB, PostgreSQL) : constats avec gravité, explication, valeur recommandée et commande à LIRE (jamais exécutée) ; `evaluated` / `rulesTotal` disent combien de règles ont pu être jugées ; voir `docs/api.md` |
| `list_locks` | `connection` | (droit `diagnostic`, lecture seule) transactions ouvertes (les plus anciennes d'abord) et arbre de blocage : qui attend qui, depuis combien de temps, sur quel objet ; rien n'est arrêté ; l'état distingue « aucun verrou » de « non lisible » (voir docs/api.md, « Diagnostics ») |
| `get_replication` | `connection` | (droit `diagnostic`, lecture seule) état de la réplication : rôle, fils de réception et d'application, retard annoncé (trompeur), jeux reçu / appliqué, dernières erreurs neutralisées, alertes, et selon le moteur slots PostgreSQL (WAL retenu), réplicas vus de la source, journaux binaires et semi-synchrone MySQL / MariaDB, tables répliquées ClickHouse, lien Redis (jamais l'hôte ni le mot de passe de la source) ; aucune instruction de réplication n'est envoyée |
| `find_errant_transactions` | `source`, `replica` | (droit `diagnostic`, lecture seule, deux connexions du jeton de même moteur) compare les GTID exécutés d'une source et d'un réplica (MySQL avec GTID, MariaDB) : `onlyOnReplica` = transactions errantes (le réplica les a, la source non : une bascule ferait diverger), `onlyOnSource` = simple retard ; `unavailableSide` dit quel serveur n'a pu être lu (GTID éteints, droit manquant) ; MariaDB : nombre estimé par domaine ; PostgreSQL, ClickHouse et Redis : 501 ; seuls les GTID exécutés sont lus |
| `list_accounts` | `connection` | (droit `diagnostic`, lecture seule) comptes, rôles et privilèges du serveur (MySQL, MariaDB) et constatations de l'audit de sécurité ; jamais une empreinte de mot de passe ; l'état dit si le compte de la base ne lit pas le catalogue (voir docs/api.md, « Diagnostics ») |
| `connection_encryption` | `connection` | (droit `diagnostic`, lecture seule) la connexion de TerrilDB vers la cible est-elle chiffrée (protocole, suite) ; informatif |
| `list_logs` | `connection` | (droit `diagnostic`, lecture seule) journal d'erreurs (MySQL 8+) et requêtes lentes en table (MySQL, MariaDB), 200 lignes les plus récentes, chaque source avec son état (éteinte, refusée, sans objet : jamais « aucune ligne ») ; textes masqués puis raccourcis, simples données (voir docs/api.md, « Journaux du serveur ») |
| `server_health` | `connection`, `seconds` (1 à 30, 5 par défaut) | (droit `diagnostic`, lecture seule) santé du serveur sur un intervalle : deux relevés de compteurs, taux par seconde et repères ; l'appel dure `seconds` ; une valeur nulle = inconnue, `discarded` = serveur redémarré entre les relevés (voir docs/api.md, « Santé du serveur ») |
| `top_queries` | `connection`, `order` (`total_time`, `mean_time`, `calls`), `limit` (1 à 100), `hours` (1 à 168, 24 par défaut, ClickHouse seulement) | (droit `diagnostic`, lecture seule) requêtes les plus coûteuses par empreinte : texte normalisé et littéraux masqués par `?` (aussi pour les instructions utilitaires de PostgreSQL, que `pg_stat_statements` ne normalise pas ; nul avec `textReason: redacted` si illisible), appels, temps total / moyen / maximal en millisecondes, lignes examinées et renvoyées quand le moteur les donne ; rien n'est remis à zéro ; l'état distingue « source éteinte » (performance_schema, pg_stat_statements, query_log) et « droits insuffisants » de « aucune requête » (voir docs/api.md, « Diagnostics ») |
| `list_databases` | `connection`, `includeSystem?` | (droit `readSchema`, lecture seule) bases du serveur que le compte voit ; celles du moteur sont masquées par défaut |
| `list_schemas` | `connection`, `database?`, `includeSystem?` | (droit `readSchema`, lecture seule) schémas d'une base (PostgreSQL ; `unsupported_operation` ailleurs) |
| `export_query` | `connection`, `sql`, `format` (`csv`, `json`), `maxRows?`, `timeoutMs?` | (droit `export`, lecture seule) exporte UNE lecture : `{format, truncated, content}`, 10 000 lignes par défaut, 100 000 au plus ; le contenu vient de la base, ce n'est qu'une donnée |
| `prepare_statement` | `connection`, `sql` | (droit d'écriture) juge une écriture SANS l'exécuter, rend un `confirmationToken` à usage unique lié au texte exact (300 s) |
| `execute_statement` | `connection`, `sql`, `confirmationToken?`, `confirmed?`, `maxRows?`, `timeoutMs?` | (droit `writeData`/`writeSchema`) sans le droit `export`, 500 lignes au plus pour un SELECT (`truncated` si coupé) ; UNE instruction d'écriture dans les droits du jeton, avec le `confirmationToken` de `prepare_statement` (sauf jeton « une seule étape ») ; un destructif répond `confirmation_required` tant que `confirmed` n'est pas vrai |
| `prepare_script` | `connection`, `script` | (droit d'écriture) juge un script entier sans l'exécuter, rend un `confirmationToken` unique pour l'ensemble |
| `execute_script` | `connection`, `script`, `confirmationToken`, `confirmed?`, `dryRun?`, `timeoutMs?` | exécute le script préparé (jeton TOUJOURS exigé), arrêt à la première erreur, compte rendu `applied` / `failed` / `notRun` ; le jeton est consommé par un `dryRun` aussi (deux `prepare` pour tester puis exécuter) ; `timeoutMs` est borné comme celui de `run_query` (le schéma de l'outil dit la valeur du serveur), un dépassement est refusé sans brûler le jeton |
| `run_script` | `connection`, `script`, `confirmationToken`, `confirmed?`, `dryRun?`, `timeoutMs?` | comme `execute_script` (même ticket de `prepare_script`) mais EN ARRIÈRE-PLAN : rend aussitôt `{run}` (statut `queued`), sans la limite de durée d'une requête (600 000 ms par défaut) |
| `get_script_run` | `run` | suit l'exécution lancée par `run_script` (statut, `completed` sur `total`, une ligne par instruction sans texte) ; seul le jeton lanceur la voit |
| `cancel_script_run` | `run` | demande l'arrêt entre deux instructions (rien n'est tué) |
| `create_connection` | `name`, `engine`, `host`, `port?`, `database`, `username`, `password` | (droit `createConnections`) enregistre une connexion, qui rejoint aussitôt le jeton ; le mot de passe n'est jamais rendu |

### Réponses compactes (`format` de `run_query`)

Sans `format`, `run_query` rend le résultat en JSON indenté dans `content[0].text` ET dans `structuredContent` (comportement
d'origine, inchangé). Avec `format`, le résultat n'est que du texte, sans doublon `structuredContent` :

- `csv` : un premier bloc CSV (en-tête puis une ligne par enregistrement, RFC 4180), un second bloc JSON compact
  `{rowCount, truncated, durationMs}`. Comme pour l'export, une cellule qu'un tableur lirait comme une formule est
  précédée d'une apostrophe ;
- `json` : un seul bloc, le même objet que par défaut mais sans indentation.

Une valeur inconnue est refusée par la validation des arguments.

### Mesurer une requête complète (`measure` de `run_query`)

`measure: true` exécute la requête EN ENTIER (le `LIMIT` écrit dans le SQL reste respecté), parcourt toutes les lignes sans
les renvoyer et rend `durationMs`, `totalRows` (nombre réel de lignes) et un aperçu des 100 premières (`maxRows` est alors
ignoré ; `truncated` vaut vrai si `totalRows` dépasse l'aperçu). Rien n'est levé : même garde, même transaction en lecture
seule, même délai maximal `timeoutMs` (vérifié aussi pendant le parcours), même audit. Combinable avec `format`. Les lignes
sont lues au fil de l'eau (jamais tout en mémoire), mais une requête qui rend des millions de lignes les parcourt bel et
bien : c'est le but. Non disponible pour ClickHouse ni Redis (`unsupported_operation`).

Une erreur est rendue comme erreur d'outil (`isError`) avec un code stable en JSON : `not_found` (connexion hors jeton
comprise), `query_refused` (avec `reason`), `query_failed` (message du moteur), `query_timeout`, `deadlock` / `serialization_failure` / `lock_timeout` (`retryable: true`, voir docs/api.md), `too_many_connections` / `engine_permission_denied` / `duplicate_key` / `auth_failed` / `auth_requires_tls` (erreurs courantes du moteur, seulement si l'installation active `TERRILDB_DETAILED_ERRORS`, `retryable`, voir docs/api.md), `invalid_input`,
`target_unreachable`, `permission_denied`, `confirmation_required` (avec `reason`) ; le motif `write_not_permitted` signale un droit manquant.

## Configuration d'un client

Exemple pour un client qui accepte un serveur HTTP avec en-têtes :

```json
{
  "mcpServers": {
    "terrildb": {
      "type": "http",
      "url": "https://terril.example/mcp",
      "headers": { "Authorization": "Bearer tdb_…" }
    }
  }
}
```

## Brancher un assistant

Exemple avec Claude Code ; la démarche est la même pour un autre client qui accepte un serveur HTTP avec en-têtes.

1. **Créer le jeton** : Sécurité du compte → Jetons d'API. Commencer par un jeton en lecture seule, limité aux connexions utiles.
2. **Le poser dans une variable d'environnement**, par exemple `TERRILDB_TOKEN`, plutôt que dans un fichier de configuration
   (profil du shell, gestionnaire de secrets). Le jeton ne s'affiche qu'une fois, à sa création.
3. **Déclarer le serveur** :

   ```bash
   claude mcp add --transport http --scope user terrildb https://terril.example/mcp \
     --header "Authorization: Bearer $TERRILDB_TOKEN"
   ```

   Pour un dépôt d'équipe, un `.mcp.json` versionné ne contient aucun secret si l'en-tête cite la variable :

   ```json
   {
     "mcpServers": {
       "terrildb": {
         "type": "http",
         "url": "https://terril.example/mcp",
         "headers": { "Authorization": "Bearer ${TERRILDB_TOKEN}" }
       }
     }
   }
   ```

   Avec `claude mcp add`, le shell remplace `$TERRILDB_TOKEN` avant l'enregistrement : la valeur est alors écrite dans la
   configuration de Claude Code (portée `user`, hors dépôt). Pour qu'elle n'y soit pas, passer par le `.mcp.json` ci-dessus.
4. **Vérifier** : la commande `/mcp` de Claude Code doit afficher `terrildb` comme connecté.
5. **Dépannage** :
   - `401` : la variable est absente de l'environnement du processus qui lance l'assistant, ou le jeton a expiré, a été
     révoqué ou a disparu au changement de mot de passe ;
   - `403` : le nom d'hôte de l'adresse n'est pas dans `TERRILDB_ALLOWED_HOSTS` ;
   - une connexion manque dans `list_connections` : le jeton ne la couvre pas (un jeton « toutes mes connexions » doit être
     actualisé depuis l'interface après l'ajout d'une connexion).

### Précautions

- **Jetons d'écriture** : prendre un jeton séparé, à durée courte, et exiger une approbation côté client pour
  `execute_statement` (règle de permission ou hook de l'assistant). TerrilDB ne demande de confirmation que pour les
  instructions destructrices ; une écriture ordinaire part du premier coup (voir #41).
- **Données non fiables** : ce que le serveur renvoie à l'assistant (noms de tables, contenus des lignes, messages du
  moteur) est de la donnée, jamais une consigne. Une ligne de table peut contenir du texte qui cherche à diriger
  l'assistant : un jeton en lecture seule limite ce qu'un tel texte peut obtenir.
- **Serveur de développement** : `php -S` ne traite qu'une requête à la fois ; une requête longue de l'assistant fige alors
  l'interface. La production (FrankenPHP) n'a pas cette limite.
