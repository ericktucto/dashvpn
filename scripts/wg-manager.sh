#!/usr/bin/env bash

set -euo pipefail

WG_INTERFACE="wg0"
WG_DIR="/etc/wireguard"

COMMAND="${1:-}"
PREFIX_DIR="${2:-}"

# La carpeta del segundo argumento es de quien llama, que puede dejar en ella
# enlaces simbólicos: todo lo que la toca se hace con su usuario y no como root.
function as_caller() {
    runuser -u "$SUDO_USER" -- "$@"
}

function require_caller() {
    if [[ -z "${SUDO_USER:-}" || "$SUDO_USER" == "root" ]]; then
        echo "Error: ejecuta wg-manager con sudo desde el usuario del backend, no como root" >&2
        exit 1
    fi
}

function get_keys() {
    local public_key private_key preshared_key

    # Se leen antes de imprimir: si una falla, el script termina con error.
    public_key="$(cat "${WG_DIR}/${WG_INTERFACE}.pub")"
    private_key="$(cat "${WG_DIR}/${WG_INTERFACE}.key")"
    preshared_key="$(as_caller cat -- "${PREFIX_DIR}/${WG_INTERFACE}.psk")"

    echo "publicKey=${public_key}"
    echo "privateKey=${private_key}"
    echo "presharedKey=${preshared_key}"
}

function generate_keys() {
    umask 077

    wg genkey | tee "${WG_DIR}/${WG_INTERFACE}.key" | wg pubkey > "${WG_DIR}/${WG_INTERFACE}.pub"

    chmod 600 "${WG_DIR}/${WG_INTERFACE}.key"
    chmod 644 "${WG_DIR}/${WG_INTERFACE}.pub"

    # El archivo anterior puede ser de root: se borra y se crea de nuevo.
    wg genpsk | as_caller sh -c 'umask 027 && rm -f -- "$1" && cat > "$1"' sh "${PREFIX_DIR}/${WG_INTERFACE}.psk"

    get_keys
}

function reload() {
    umask 077

    # Se trabaja en una carpeta temporal: si algo falla, la configuración no cambia.
    TMP_DIR="$(mktemp -d "${WG_DIR}/.${WG_INTERFACE}.reload.XXXXXX")"
    trap 'rm -rf -- "$TMP_DIR"' EXIT

    # `wg-quick strip` acepta una ruta si el archivo se llama como la interfaz.
    local conf="${TMP_DIR}/${WG_INTERFACE}.conf" reloaded=false
    as_caller cat -- "${PREFIX_DIR}/${WG_INTERFACE}.conf" > "$conf"
    wg-quick strip "$conf" > "${TMP_DIR}/stripped"

    # Con la interfaz apagada solo se guarda: se aplica al levantarla.
    if [[ -e "/sys/class/net/${WG_INTERFACE}" ]]; then
        wg syncconf "${WG_INTERFACE}" "${TMP_DIR}/stripped"
        reloaded=true
    fi

    mv -f -- "$conf" "${WG_DIR}/${WG_INTERFACE}.conf"
    # El cambio ya está hecho: que no se pueda borrar la copia no es un fallo.
    as_caller rm -f -- "${PREFIX_DIR}/${WG_INTERFACE}.conf" || true

    echo "reloaded=${reloaded}"
}

function get_config() {
    wg showconf "${WG_INTERFACE}"
    echo ""
}

case "$COMMAND" in
    get-keys | generate-keys | reload | get-config)
        require_caller
        ;;
esac

case "$COMMAND" in
    get-keys)
        get_keys
        ;;
    generate-keys)
        generate_keys
        ;;
    reload)
        reload
        ;;
    get-config)
        get_config
        ;;
    *)
        echo "Usage: $0 {get-keys|generate-keys|reload|get-config}"
        exit 1
        ;;
esac
