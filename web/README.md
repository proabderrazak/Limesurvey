# Mise à jour LimeSurvey depuis le navigateur

Une page web, protégée par mot de passe, qui fait la même chose que `limesurvey-update.sh`, mais sans SSH :

1. vérifications (droits, extensions PHP, base de données, espace disque) ;
2. téléchargement de la version choisie depuis GitHub ;
3. extraction ;
4. **sauvegarde de la base**, contrôlée (toutes les tables doivent y être) ;
5. préparation de la nouvelle version : conservation de `config.php`, `security.php`, `upload/`, des plugins et thèmes ajoutés, de tout ce qui n'appartient pas à LimeSurvey (autre application, `.user.ini`…) et, si l'option est cochée, de votre `.htaccess` ;
6. bascule, par renommage de dossiers, en quelques instants ;
7. migration de la base, avec le PHP en ligne de commande si l'hébergeur le permet. Sinon, la page vous guide pour la terminer depuis l'administration LimeSurvey ;
8. vidage des caches.

Elle propose aussi :

- un **retour arrière** (fichiers et base) ;
- une **sauvegarde seule de la base** ;
- la **suppression des anciennes versions** de LimeSurvey ;
- la **gestion des sauvegardes** : liste avec date et taille, **téléchargement** (fichier `.sql`, réimportable avec phpMyAdmin), suppression d'une sélection, ou conservation des N plus récentes seulement. La sauvegarde nécessaire au retour arrière de la dernière mise à jour est verrouillée.

Le travail est découpé en étapes de quelques secondes, que la page enchaîne automatiquement : cela fonctionne même avec une limite d'exécution PHP très basse. Si vous fermez l'onglet pendant une opération, elle reprend quand vous rouvrez la page.

Seules les bases **MySQL / MariaDB** sont prises en charge.

## Installation

1. Copiez le dossier `web/` **à côté** de LimeSurvey (pas dedans), sous un nom de votre choix, par exemple :
   ```bash
   cp -r ~/limesurvey-updater/web ~/htdocs/maj-limesurvey
   ```
2. Copiez `config.sample.php` en `config.php`, puis renseignez :
   - `password` : au moins 12 caractères ;
   - `limesurvey_dir` : le dossier de LimeSurvey ;
   - `limesurvey_url` : l'adresse publique de LimeSurvey ;
   - `backup_dir` : de préférence en dehors du dossier web.
3. Ouvrez la page dans le navigateur (par exemple `https://votre-domaine/maj-limesurvey/`).

## Sécurité

- **Accès** : mot de passe obligatoire, blocage de 15 min après 5 échecs, session expirée après 2 h d'inactivité, protection CSRF. Vous pouvez aussi restreindre l'accès à des adresses IP (`allowed_ips`).
- **Données** : le dossier `data/` (état, journaux, éventuelles sauvegardes) est en `700` et interdit d'accès par `.htaccess`.
- **Quand vous ne vous en servez pas**, renommez ou supprimez le dossier de l'outil.

## Mettre l'outil à jour

```bash
git -C ~/limesurvey-updater pull && cp ~/limesurvey-updater/web/index.php ~/htdocs/maj-limesurvey/
```
