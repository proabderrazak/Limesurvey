<?php
/*
 * Configuration de l'outil web de mise à jour LimeSurvey.
 * Copiez ce fichier en « config.php » dans le même dossier, puis adaptez-le.
 */
return [
    // Mot de passe d'accès à la page (12 caractères minimum).
    // Texte en clair, ou hash généré par password_hash() (commence par $2y$ ou $argon2).
    'password' => '',

    // Dossier de l'installation LimeSurvey à mettre à jour (absolu, ou relatif via __DIR__).
    'limesurvey_dir' => __DIR__ . '/../limesurvey',

    // Adresse publique de LimeSurvey (lien vers l'administration).
    'limesurvey_url' => 'https://survey.example.com/',

    // Dossier des sauvegardes de la base : de préférence EN DEHORS du dossier web.
    // S'il n'est pas accessible, l'outil utilise data/backups (protégé par .htaccess).
    'backup_dir' => __DIR__ . '/../../backups-limesurvey',

    // Conserver votre .htaccess plutôt que celui de la nouvelle version.
    'keep_htaccess' => true,

    // Binaire PHP en ligne de commande pour migrer la base (vide = détection automatique).
    // Si aucun n'est utilisable, la migration se termine depuis l'administration LimeSurvey.
    'php_cli' => '',

    // Adresses IP autorisées à ouvrir la page (vide = toutes).
    'allowed_ips' => [],

    // Avancé : archive à utiliser au lieu de GitHub. URL ou chemin local ;
    // « {tag} » est remplacé par la version (ex. 7.12.0+261124).
    'archive_url' => '',
];
