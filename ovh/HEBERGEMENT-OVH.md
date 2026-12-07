# Mazbar sur l'hébergement OVH du club

Cette variante fait tourner la caisse sur l'**hébergement mutualisé OVH** du club (le même que Dolibarr), au lieu de Netlify. La tablette, l'écran et le terminal SumUp Solo ne changent pas : seul le serveur change.

| | Netlify | OVH (cette variante) |
|---|---|---|
| Page de caisse | `public/` | `public/` (identique) |
| Paiement SumUp | `netlify/functions/sumup.js` (Node) | `ovh/web/api/sumup.php` (PHP) |
| Base de données | `netlify/functions/data.mjs` (Netlify Blobs) | `ovh/web/api/data.php` (fichiers JSON dans un dossier privé) |
| Clés secrètes | variables d'environnement Netlify | `mazbar-prive/config.php`, hors du site |
| Mise en ligne | automatique depuis GitHub | envoi des fichiers par FTP (ou gestionnaire de fichiers OVH) |

La caisse appelle désormais `api/sumup` et `api/data` sur les deux hébergements (Netlify les redirige vers ses fonctions), donc le même `public/` sert aux deux : on peut basculer sans rien perdre et revenir en arrière.

## Ce qu'il faut

- L'hébergement mutualisé OVH du club, avec PHP 8.1 ou plus récent (extensions `curl` et `mbstring`, présentes par défaut).
- Un **sous-domaine dédié**, par exemple `bar.cnmaz.fr`, avec un **certificat SSL** (Let's Encrypt, gratuit chez OVH). Le HTTPS est obligatoire : sans lui, la tablette ne peut pas installer la caisse.
- Un accès FTP/SFTP à l'hébergement (identifiants dans l'espace client OVH → Hébergements → FTP-SSH), ou le gestionnaire de fichiers « Net2FTP ».

## Étape 1 : préparer l'archive

Sur un ordinateur avec ce dépôt : `./ovh/preparer.sh` crée `dist/mazbar-ovh.zip`, qui contient :

```
mazbar/          ← le site : page de caisse + api/*.php + .htaccess
mazbar-prive/    ← HORS du site : config.php (à créer) + donnees/
.ovhconfig       ← version de PHP (8.3)
```

## Étape 2 : créer le sous-domaine

Espace client OVH → *Web Cloud → Hébergements →* l'hébergement du club → onglet **Multisite** → *Ajouter un domaine ou sous-domaine* :

- Domaine : `bar.cnmaz.fr` (ou le nom choisi).
- Dossier racine : **`mazbar`**.
- Cochez **SSL** (et laissez le CDN décoché).

Attendez que le certificat SSL soit actif (quelques minutes à quelques heures) : `https://bar.cnmaz.fr` doit s'ouvrir sans alerte.

## Étape 3 : envoyer les fichiers

À la racine FTP de l'hébergement (là où se trouve déjà `www/`) :

1. Envoyez le dossier `mazbar/` et le dossier `mazbar-prive/` **côte à côte**. `mazbar-prive` ne doit **jamais** se trouver dans `mazbar/` ni dans `www/`.
2. `.ovhconfig` : s'il existe déjà un `.ovhconfig` à la racine (utilisé par Dolibarr), **ne l'écrasez pas** ; vérifiez seulement que `app.engine.version` vaut 8.1 ou plus. Sinon, envoyez celui de l'archive.
3. Dans `mazbar-prive/`, copiez `config.example.php` en **`config.php`** et renseignez-le : mêmes valeurs que les variables Netlify (code d'accès `CAISSE_TOKEN`, clé API, code marchand, clé d'affiliation, identifiant d'application). Reprendre le **même** `CAISSE_TOKEN` évite de le ressaisir sur les tablettes.

Le dossier `mazbar-prive/donnees/` se remplit tout seul (catalogue, commandes, pointages, code administrateur).

## Étape 4 : vérifier

1. Ouvrez `https://bar.cnmaz.fr` : la caisse s'affiche.
2. Ouvrez `https://bar.cnmaz.fr/api/lib.php` et `https://bar.cnmaz.fr/mazbar-prive/config.php` : vous devez obtenir une **erreur 403 ou 404** (fichiers protégés).
3. Sur la caisse, *Réglages* → code d'accès → *Enregistrer* : la ligne **Base** doit indiquer que la base est jointe. Touchez **Tester la connexion** : « Solo … en ligne ». Le Solo reste appairé au compte SumUp : inutile de le réappairer.
4. Faites un paiement de 1 €, comme à la première installation.

## Étape 5 : basculer depuis Netlify (reprise des données)

Les données Netlify ne passent pas toutes seules sur OVH. On utilise la sauvegarde de la caisse :

1. **Avant de basculer**, sur la caisse Netlify : vérifiez qu'aucune commande n'est « à envoyer », puis *Admin → Sauvegarder (fichier)*. Vous obtenez `mazbar-sauvegarde-AAAA-MM-JJ.json`.
2. Sur la caisse OVH (`https://bar.cnmaz.fr`) : saisissez le code d'accès, **créez le code administrateur** (il n'est pas dans la sauvegarde), puis *Admin → Restaurer une sauvegarde* avec ce fichier. Catalogue, commandes, pointages et nom de caisse sont repris, sans doublon.
3. Sur chaque tablette : **désinstallez** l'application Netlify, ouvrez `https://bar.cnmaz.fr/#k=VOTRE_CODE` dans Chrome, puis *Installer l'application*. Une nouvelle adresse = une nouvelle application pour Android.
4. Gardez le site Netlify quelques semaines en secours, puis supprimez-le.

## Mettre à jour la caisse

1. `./ovh/preparer.sh`, puis renvoyez **uniquement le dossier `mazbar/`** (jamais `mazbar-prive/`, qui contient vos clés et vos données).
2. Incrémentez toujours `APP_VERSION` dans `public/index.html` et le nom du cache dans `public/sw.js`.

## Gestion des stocks (version 1.3.0)

*Admin → Stocks* donne le stock de chaque boisson suivie, décompté automatiquement à chaque vente, sur toutes les caisses.

- **Suivi et seuils d'alerte** : cochez les boissons à compter (bouteilles, canettes, bières…) et laissez décochées celles qu'on ne compte pas à l'unité (café, cocktails préparés). Le seuil d'alerte signale les boissons à réapprovisionner.
- **Livraison reçue** : saisissez les quantités reçues, elles s'ajoutent au stock.
- **Inventaire** : saisissez les quantités comptées, elles remplacent le stock. Faites-le de préférence caisse fermée, toutes les ventes envoyées.
- **Perte, casse, offert** : sorties sans vente.
- **Historique des mouvements** : ventes, livraisons, inventaires et pertes, avec export CSV.

À la caisse, chaque tuile suivie indique le stock restant (panier déduit), en orange sous le seuil et « Épuisé » à zéro. La vente d'une boisson épuisée reste possible (le stock peut être faux), avec un avertissement.

Les données sont dans `mazbar-prive/donnees/stock.json` (stock actuel) et `mazbar-prive/donnees/stock-mvts/AAAA-MM.json` (journal par mois). Le stock est compté en unités vendues : une boisson vendue = une unité. Une même fût servi en 25 cl et 50 cl se suit donc comme deux boissons séparées.

## Sauvegarde et sécurité

- Les données sont dans `mazbar-prive/donnees/` (fichiers JSON lisibles). OVH sauvegarde l'hébergement chaque jour ; gardez en plus une sauvegarde *Admin → Sauvegarder (fichier)* de temps en temps.
- **Code administrateur oublié** : supprimez `mazbar-prive/donnees/config.json` par FTP, puis recréez un code. Le catalogue et les commandes ne sont pas touchés (le nom partagé de la caisse est à ressaisir).
- **Tablette perdue** : changez `CAISSE_TOKEN` dans `mazbar-prive/config.php` (effet immédiat, sans redéploiement), puis ressaisissez-le sur les autres tablettes.
- Ne mettez jamais `config.php` sur GitHub (il est dans `.gitignore`).

## Dépannage propre à OVH

| Symptôme | Cause probable |
|---|---|
| Erreur 404 sur `api/data` ou `api/sumup` | `.htaccess` absent du dossier `mazbar/` (fichier caché : activez l'affichage des fichiers cachés dans le logiciel FTP). |
| « Code d'accès refusé » partout | `mazbar-prive/config.php` absent, mal placé (il doit être à côté de `mazbar/`) ou `CAISSE_TOKEN` vide. |
| « Erreur interne de la base de données » | Dossier `mazbar-prive/donnees/` non inscriptible, ou version de PHP trop ancienne (voir `.ovhconfig`). Journaux : espace client OVH → *Statistiques et logs*. |
| « SumUp injoignable depuis le serveur » | Pare-feu sortant de l'hébergement, ou panne passagère chez SumUp. |
| La tablette ne propose pas « Installer l'application » | Certificat SSL pas encore actif sur le sous-domaine. |
