# Hades-server

Backend **Hades** basé sur **Laravel 13 (PHP 8.3+)**.

## Prérequis

- PHP 8.3+
- Composer

## Installation & commandes utiles

```bash
# Installer les dépendances PHP
composer install

# Copier l'environnement et générer la clé
cp .env.example .env
php artisan key:generate

# Exécuter les migrations
php artisan migrate

# Lancer le serveur de développement
php artisan serve

# Lancer les tests
php artisan test
```
