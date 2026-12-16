# Capacitamente - Asistente IA para Cursos

Plugin de WordPress integrado a **LearnPress** para apoyar la creación, actualización asistida, generación de recursos educativos y medición de tiempos (*Antes / Después*) con Inteligencia Artificial Generativa (OpenAI y Google Gemini) en **Fundación Capacitamente**.

## Actualizaciones en 1 clic desde GitHub hacia WordPress

Este plugin incluye un actualizador nativo (`includes/class-github-updater.php`) conectado a **GitHub Releases** de este repositorio (`carlosalbernal2000-dot/capacitamente-ia-cursos`).

### Cómo publicar una nueva actualización
Desde la raíz del proyecto en PowerShell:

```powershell
.\scripts\publish-release.ps1 -Version "0.5.2" -Message "Descripción breve del cambio"
```

Esto automáticamente:
1. Actualiza la versión en `capacitamente-ia-cursos.php`.
2. Hace `commit` y `push` a `main`.
3. Crea y sube el tag `v0.5.2`.
4. **GitHub Actions** empaqueta `capacitamente-ia-cursos.zip` y publica el Release en GitHub.
5. En WordPress (`wp-admin/plugins.php`), haz clic en **Buscar actualización (GitHub)** y luego en **Actualizar ahora**.
