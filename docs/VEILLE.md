# Veille planifiée IA Search Engine

Le socle de veille est exécuté uniquement en CLI (`cli/veille.php`). Le schéma est créé/mis à jour de façon idempotente au démarrage.

## Commandes

```bash
# Vérifier le schéma et lister les sources
php cli/veille.php --list-sources

# Ajouter une source RSS/Atom ou une page HTML
php cli/veille.php --add-source="https://exemple.tld/flux.xml" --name="Flux exemple" --type=rss
php cli/veille.php --add-source="https://exemple.tld/article" --name="Page exemple" --type=page

# Lancer un run de veille (collecte, déduplication, synthèse Ollama citée [n], rapports MD + PDF)
php cli/veille.php

# Forcer un modèle ou limiter le nombre d'éléments par source
php cli/veille.php --model=qwen2.5:7b --max-items=10
```

Les rapports horodatés sont écrits dans `rapports/veille/` (`veille-YYYYmmdd-His-runID.md` et `.pdf`).

## Exemple cron (non installé automatiquement)

```cron
# Veille quotidienne à 07:00 — à installer manuellement dans le crontab de l'utilisateur du site
0 7 * * * cd /home/gabriel-cassano-iasearchengine/htdocs/iasearchengine.gabriel-cassano.be && /usr/bin/php cli/veille.php >> /home/gabriel-cassano-iasearchengine/logs/veille.log 2>&1
```

## Exemple systemd (non activé)

`~/.config/systemd/user/iasearchengine-veille.service` :

```ini
[Unit]
Description=IASearchEngine veille planifiée

[Service]
Type=oneshot
WorkingDirectory=/home/gabriel-cassano-iasearchengine/htdocs/iasearchengine.gabriel-cassano.be
ExecStart=/usr/bin/php cli/veille.php
```

`~/.config/systemd/user/iasearchengine-veille.timer` :

```ini
[Unit]
Description=Timer veille IASearchEngine

[Timer]
OnCalendar=*-*-* 07:00:00
Persistent=true

[Install]
WantedBy=timers.target
```

Activation manuelle ultérieure (non effectuée ici) : `systemctl --user enable --now iasearchengine-veille.timer`.
