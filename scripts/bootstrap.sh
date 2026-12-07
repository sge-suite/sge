#!/usr/bin/env bash
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

INSTALL_DEV=false
COMPOSER_ONLY=false
DEPLOY_ARGS=()

usage() {
    cat <<'EOF'
Uso: ./scripts/bootstrap.sh [opções] [-- opções_do_sge_deploy...]

Prepara o ambiente inicial do SGE antes do Artisan estar disponível:
  1. Valida PHP >= 8.5 e Composer.
  2. Cria o arquivo .env a partir de .env.example (se ainda não existir).
  3. Instala as dependências PHP (vendor/) com Composer.
  4. Executa automaticamente "php artisan sge:deploy --skip-composer".

Opções do bootstrap:
  --dev            Inclui dependências de desenvolvimento no composer install.
  --composer-only  Instala apenas o vendor/ e não executa "php artisan sge:deploy".
  -h, --help       Exibe esta ajuda.

Qualquer outra opção (ex.: --skip-build, --skip-seed, --skip-admin, --no-interaction)
é repassada diretamente para "php artisan sge:deploy".
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dev)
            INSTALL_DEV=true
            shift
            ;;
        --composer-only)
            COMPOSER_ONLY=true
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        --)
            shift
            DEPLOY_ARGS+=("$@")
            break
            ;;
        *)
            DEPLOY_ARGS+=("$1")
            shift
            ;;
    esac
done

cd "${APP_DIR}"

info() {
    printf '\033[1;34m[SGE]\033[0m %s\n' "$1"
}

warn() {
    printf '\033[1;33m[AVISO]\033[0m %s\n' "$1" >&2
}

err() {
    printf '\033[1;31m[ERRO]\033[0m %s\n' "$1" >&2
}

if [[ "$(id -u)" -eq 0 ]]; then
    err "Não execute este script como root. Use o usuário da aplicação (ex.: sudo -u www-data ./scripts/bootstrap.sh)."
    exit 1
fi

if ! command -v php >/dev/null 2>&1; then
    err "PHP não encontrado no PATH. Instale PHP 8.5+ antes de continuar."
    exit 1
fi

if ! php -r 'exit(version_compare(PHP_VERSION, "8.5.0", ">=") ? 0 : 1);'; then
    CURRENT_PHP="$(php -r 'echo PHP_VERSION;')"
    err "PHP ${CURRENT_PHP} detectado. O SGE exige PHP 8.5 ou superior."
    exit 1
fi

if ! command -v composer >/dev/null 2>&1; then
    err "Composer não encontrado no PATH. Instale o Composer 2 antes de continuar."
    exit 1
fi

if [[ ! -f ".env" ]]; then
    if [[ ! -f ".env.example" ]]; then
        err "Arquivo .env.example não encontrado em ${APP_DIR}."
        exit 1
    fi

    install -m 600 .env.example .env
    warn "Arquivo .env criado a partir de .env.example (permissão 0600)."
    cat <<EOF

Configure o arquivo ${APP_DIR}/.env antes de prosseguir com o deploy:
  - APP_ENV=production, APP_DEBUG=false e APP_URL=https://...
  - DB_* (PostgreSQL 18)
  - MEILISEARCH_HOST e MEILISEARCH_KEY
  - DOCUMENT_PDF_CONVERTER_URL (Gotenberg)
  - MAIL_* (SMTP institucional) e BACKUP_*

Depois de editar o .env, execute novamente:
  ./scripts/bootstrap.sh
EOF
    exit 0
fi

COMPOSER_CMD=(composer install --no-interaction --optimize-autoloader)
if [[ "${INSTALL_DEV}" == false ]]; then
    COMPOSER_CMD+=(--no-dev)
fi

info "Instalando dependências PHP (${COMPOSER_CMD[*]})..."
"${COMPOSER_CMD[@]}"

if [[ "${COMPOSER_ONLY}" == true ]]; then
    info "Dependências PHP instaladas. Execute 'php artisan sge:deploy --skip-composer' quando estiver pronto."
    exit 0
fi

info "Iniciando deploy inicial via Artisan (php artisan sge:deploy)..."
exec php artisan sge:deploy --skip-composer ${DEPLOY_ARGS[@]+"${DEPLOY_ARGS[@]}"}
