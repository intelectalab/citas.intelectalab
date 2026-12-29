# Que nginx no guarde lo que se escribe en los buscadores

**Aplicado en el servidor el 2026-12-28.** El registro conserva su nombre anterior, `/var/log/nginx/citas.access.log`. Estos pasos sirven para repetirlo en otra instalación.

## Por qué

Cuando alguien busca un cliente en el panel, la dirección lleva lo que escribió: `/api/customers?search=María Quispe`. Nginx anota la dirección completa en su registro (`access.log`), así que ahí quedan nombres, teléfonos, DNI y correos de clientes, en texto simple y durante semanas. También quedan las firmas de los enlaces de descarga.

Con este cambio nginx anota solo la ruta: `/api/customers`. Se sigue viendo quién entró, a qué hora, a qué página y si falló. Lo que se pierde: al revisar un error ya no se ve con qué filtros se pidió.

Tampoco se guarda lo que va después del `?` en la página de origen (*referer*).

## Pasos

El servidor es compartido: el archivo nuevo solo **define** un formato, no cambia el registro de los otros sitios.

1. Entrar al servidor (109.199.110.100) y copiar el formato:

```bash
sudo cp /var/www/citas/deploy/nginx/citas-registro.conf /etc/nginx/conf.d/citas-registro.conf
```

2. Guardar una copia del sitio y ver qué registro usa hoy:

```bash
sudo cp -p /etc/nginx/sites-available/citaspro360.conf /root/citaspro360.conf.antes-registro
grep -n "access_log" /etc/nginx/sites-available/citaspro360.conf
```

3. En `/etc/nginx/sites-available/citaspro360.conf`, dentro de **cada** bloque `server { ... }`, dejar esta línea. Si ya había un `access_log`, se cambia por esta; si no había, se agrega:

```nginx
access_log /var/log/nginx/citas.access.log citas_sin_consulta;
```

Si dentro de un `location` hay otro `access_log` (que no sea `off`), también se cambia: el de adentro gana.

4. Probar y recargar. Si `nginx -t` da error, no recargar:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

## Cómo comprobarlo

```bash
curl -s -o /dev/null "https://citaspro360.com/api/modules?search=prueba-de-registro"
sudo grep -c "prueba-de-registro" /var/log/nginx/citas.access.log
sudo tail -n 3 /var/log/nginx/citas.access.log
```

El segundo comando debe responder `0`, y en el tercero debe verse `/api/modules` sin nada después.

## Lo que ya quedó guardado

Los registros anteriores siguen teniendo las búsquedas. Se borran solos cuando les toca (`/etc/logrotate.d/nginx`, normalmente 14 días). Para no esperar hay que borrar las líneas de este sitio a mano; antes, confirmarlo con Geraldine, porque son archivos que también usan los otros sistemas del servidor.

## Límites

- El registro de **errores** de nginx (`error_log`) escribe la dirección completa cuando algo falla y nginx no permite cambiarle el formato. Son pocas líneas. No poner ese registro en nivel `info` ni `debug`.
- Las rutas que llevan un código dentro (`/cita/<código>`) se siguen anotando, porque el código es parte de la ruta y no va después del `?`.

## Para volver atrás

```bash
sudo cp -p /root/citaspro360.conf.antes-registro /etc/nginx/sites-available/citaspro360.conf
sudo rm /etc/nginx/conf.d/citas-registro.conf
sudo nginx -t && sudo systemctl reload nginx
```
