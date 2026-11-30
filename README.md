# limesurvey-update.sh

> **Sans SSH ?** Le dossier [`web/`](web/README.md) contient la même chose sous forme de page web.

Script Bash qui met à jour une installation LimeSurvey (3.x à 7.x), avec sauvegarde et retour arrière.

## Ce que fait le script

1. **Vérifications** : lit la version installée (`application/config/version.php`) et la configuration de la base (`config.php`).
2. **Choix de la version** : prend la dernière version publiée sur GitHub *dans la même version majeure*. Pour changer de version majeure, il faut `--allow-major`. Vous pouvez aussi donner une version précise (`-v`) ou une archive locale ou distante (`-s`).
3. **Sauvegardes** dans `/var/backups/limesurvey` :
   - la base de données (`mysqldump` / `pg_dump`, uniquement les tables qui ont le préfixe LimeSurvey) ;
   - une archive `tar.gz` des fichiers.
4. **Nouvelle arborescence** préparée à côté de l'installation. Elle reçoit :
   - `config.php`, `security.php` (les clés de chiffrement) et tout autre fichier de `application/config` absent de la nouvelle version ;
   - `upload/` (fichiers des enquêtes, thèmes et plugins utilisateurs), copié en liens physiques, donc instantané et sans espace disque en plus ;
   - les plugins et thèmes ajoutés à la main dans `plugins/` et `themes/` ;
   - tout ce qui, à la racine, n'appartient pas à LimeSurvey (autre application, `.user.ini`…) ;
   - si votre `.htaccess` est différent de celui de la nouvelle version, le script affiche un avertissement : ajoutez `--keep .htaccess` pour garder le vôtre ;
   - les chemins passés avec `--keep`.
5. **Bascule** par simple renommage de répertoires, ce qui limite l'interruption à quelques secondes. L'ancienne version reste dans `.<nom>.old-<version>-<date>`.
6. **Migration de la base** avec `php application/commands/console.php updatedb`, lancée sous l'utilisateur web. Le script vérifie ensuite la version du schéma enregistrée en base.
7. **Si la migration échoue**, le retour arrière est automatique : les fichiers et la base sont restaurés, et les tables créées entre-temps sont supprimées.
8. **Vidage des caches** (`tmp/assets`, `tmp/runtime`).

## Utilisation

```bash
sudo ./limesurvey-update.sh check    -d /var/www/limesurvey   # version installée / disponible
sudo ./limesurvey-update.sh list     -d /var/www/limesurvey   # versions disponibles
sudo ./limesurvey-update.sh update   -d /var/www/limesurvey --dry-run
sudo ./limesurvey-update.sh update   -d /var/www/limesurvey
sudo ./limesurvey-update.sh update   -d /var/www/limesurvey -v 6.6.4
sudo ./limesurvey-update.sh update   -d /var/www/limesurvey -s limesurvey6.6.4+241008.zip
sudo ./limesurvey-update.sh rollback -d /var/www/limesurvey
```

`./limesurvey-update.sh --help` affiche toutes les options : `--yes`, `--keep`, `--web-user`, `--php`, `--backup-dir`, `--no-db-backup`, `--skip-db-upgrade`, `--no-auto-rollback`, `--force`…

Mise à jour automatique, par exemple chaque dimanche à 3 h, en cron :

```
0 3 * * 0  root  /opt/limesurvey-update.sh update -d /var/www/limesurvey -y >> /var/log/limesurvey-update.log 2>&1
```

## Hébergement mutualisé (sans root)

Lancez le script avec `bash` (certains hébergeurs interdisent l'exécution directe), sans `sudo`, et placez les sauvegardes dans votre dossier personnel :

```bash
bash ~/limesurvey-updater/limesurvey-update.sh update -d ~/htdocs/mon-site -b ~/backups-limesurvey --dry-run
```

Le script fonctionne aussi dans les terminaux réduits, comme celui de LWS, où `basename`, `dirname`, `head`, `cat`, `stat`, `mktemp`, `tee` ou `base64` n'existent pas. Il vérifie que toutes les commandes nécessaires sont présentes avant de modifier quoi que ce soit.

Prévoyez environ trois fois la taille de l'installation en espace libre : l'archive téléchargée, la nouvelle arborescence et la sauvegarde.

## Prérequis

- `bash`, `php` (CLI), `curl`, `tar`, `gzip`, `git` (pour lister les versions) ; `unzip` pour les archives `.zip`.
- MySQL/MariaDB : `mysql` + `mysqldump` (ou `mariadb` + `mariadb-dump`).
- PostgreSQL : `psql`, `pg_dump`, `pg_restore`.
- Le répertoire parent de l'installation doit être accessible en écriture (le script y fait la bascule).
- MSSQL n'est pas pris en charge pour la sauvegarde automatique : sauvegardez la base vous-même, puis lancez le script avec `--no-db-backup`.

## Après la mise à jour

Une fois le site vérifié, supprimez l'ancien répertoire `.<nom>.old-…` indiqué à la fin de l'exécution, ainsi que les anciennes sauvegardes de `/var/backups/limesurvey`.
