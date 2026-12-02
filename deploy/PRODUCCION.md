# Subir Belly a producción

Servidor: `/var/www/belly`  
API: `/var/www/belly/api`  
Front (código): `/var/www/belly/front-src`  
Front (publicado): `/var/www/belly/front`  
Socket: servicio systemd `belly-socket`

---

## Orden completo (API + Front)

Conéctate por SSH y corre **en este orden**:

### 1. API — código y base de datos

```bash
cd /var/www/belly/api
git pull origin main
```

Si hubo **migraciones nuevas** (tablas o columnas), ejecútalas.  
Ejemplos de este proyecto:

```bash
php spark migrate -n Belly\\Recordatorios
php spark migrate -n Belly\\Citas
```

Si no sabes el namespace, o hay varias:

```bash
# Solo si tu entorno de prod lo soporta (a veces falla por migraciones viejas)
php spark migrate --all
```

Si cambió el **menú / permisos / módulos** (`CatalogoAcceso`):

```bash
php spark catalogo:sincronizar
```

Siempre al final del API:

```bash
php spark cache:clear
```

### 2. Socket — reiniciar (envíos y recordatorios)

No usamos `pm2`. Usamos systemd:

```bash
systemctl restart belly-socket
systemctl status belly-socket --no-pager
```

Debe verse `active (running)`.

### 3. Front — build y publicar

```bash
cd /var/www/belly/front-src
git pull origin main
npm ci
npm run build
```

Publicar el `dist` (el sitio sirve desde `/var/www/belly/front`, **no** desde `front-src`):

```bash
rm -rf /var/www/belly/front/*
cp -r dist/. /var/www/belly/front/
chown -R www-data:www-data /var/www/belly/front
```

### 4. Comprobar

```bash
cd /var/www/belly/api
php spark recordatorios:probar
# opcional:
php spark whatsapp:probar-plantillas
```

En el navegador: recarga forzada (Ctrl+F5) en la app.

---

## Solo API (sin tocar front)

```bash
cd /var/www/belly/api
git pull origin main
php spark migrate -n Belly\\NombreDelModulo   # si aplica
php spark catalogo:sincronizar                # si cambió menú/permisos
php spark cache:clear
systemctl restart belly-socket
```

## Solo Front (sin tocar API)

```bash
cd /var/www/belly/front-src
git pull origin main
npm ci
npm run build
rm -rf /var/www/belly/front/*
cp -r dist/. /var/www/belly/front/
chown -R www-data:www-data /var/www/belly/front
```

---

## Antes de subir (en tu PC)

1. Commitea y pushea a `main`:
   - API → repo `belly-api`
   - Front → repo `belly-front`
2. **No** subas `.env` de local a producción.
3. En producción el `.env` debe tener `WHATSAPP_MOCK = false` (Meta real).

---

## Errores frecuentes

| Problema | Qué hacer |
|----------|-----------|
| `cd /ruta/...` no existe | Usa `/var/www/belly/api` o `/var/www/belly/front-src` |
| `Could not open input file: spark` | Estás fuera de `/var/www/belly/api` |
| `pm2: command not found` | Usa `systemctl restart belly-socket` |
| `rsync ... dist failed` | El `dist` está en `front-src`, no en `front`. Usa `cp -r dist/. /var/www/belly/front/` desde `front-src` |
| Build TS falla | Corrige en local, push, `git pull` otra vez y `npm run build` |
| Menú nuevo no aparece | `php spark catalogo:sincronizar` y cierra/abre sesión en la app |
| Recordatorios no salen | `systemctl status belly-socket` y reinicia si hace falta |

---

## Cheat sheet (copiar/pegar)

```bash
# === API ===
cd /var/www/belly/api && git pull origin main
php spark cache:clear
systemctl restart belly-socket

# === FRONT ===
cd /var/www/belly/front-src && git pull origin main
npm ci && npm run build
rm -rf /var/www/belly/front/* && cp -r dist/. /var/www/belly/front/
chown -R www-data:www-data /var/www/belly/front
```
