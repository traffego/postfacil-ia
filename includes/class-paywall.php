<?php
/**
 * Controle de acesso ao plugin baseado em licença de uso externa.
 * Bloqueia usuários não-pagantes/sem licença ativa e exibe a página de paywall.
 */
defined( 'ABSPATH' ) || exit;

class WPAIP_Paywall {

    const CACHE_META_KEY = 'wpaip_license_access';
    const CACHE_TIME_KEY = 'wpaip_license_access_ts';
    const DEFAULT_SERVER = WPAIP_LICENSE_SERVER_URL;

    public static function init(): void {
        add_action( 'admin_init', [ __CLASS__, 'check_access' ] );
        add_action( 'wp_ajax_wpaip_activate_paywall_license', [ __CLASS__, 'ajax_activate_paywall_license' ] );
    }

    // ── Verificação de acesso ─────────────────────────────────────────────────

    public static function check_access(): void {
        // Só atua nas páginas do plugin
        $screen_id = get_current_screen()?->id ?? '';
        $page      = sanitize_text_field( $_GET['page'] ?? '' );

        $is_plugin_page = (
            str_contains( $page, WPAIP_SLUG ) ||
            str_contains( $screen_id, WPAIP_SLUG )
        );

        if ( ! $is_plugin_page ) {
            return;
        }

        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return;
        }

        // 1. Verificar se a licença é ativa no servidor externo
        if ( self::is_license_active( $user_id ) ) {
            return;
        }

        // 2. Bloquear → renderizar paywall e encerrar
        self::render_blocked_page();
        exit;
    }

    // ── Método Principal de Verificação de Licença ────────────────────────────

    public static function is_license_active( int $user_id ): bool {
        $license_key = trim( WPAIP_Security::decrypt( WPAIP_Settings::get( 'license_key', '' ) ) );
        $server_url  = WPAIP_Settings::get( 'license_server_url', self::DEFAULT_SERVER );

        if ( empty( $server_url ) ) {
            $server_url = self::DEFAULT_SERVER;
        }

        // Sem chave de licença configurada = BLOQUEADO (sem acesso)
        if ( empty( $license_key ) ) {
            return false;
        }

        // Verificar se foi solicitado forçar verificação sem cache (?force_check=1)
        $force = ! empty( $_GET['force_check'] );

        if ( ! $force ) {
            $cache_ts  = (int) get_user_meta( $user_id, self::CACHE_TIME_KEY, true );
            $cache_val = get_user_meta( $user_id, self::CACHE_META_KEY, true );

            // Se o cache for VÁLIDO e ATIVO (1) há menos de 5 minutos (300s), aprova direto
            if ( $cache_ts && ( time() - $cache_ts ) < 300 && $cache_val === '1' ) {
                return true;
            }
        }

        // Se o cache expirou, estava bloqueado ou force=1, consulta o servidor de licenças AO VIVO
        $result = self::verify_on_server( $license_key, $server_url );

        // Gravar cache atualizado no banco
        update_user_meta( $user_id, self::CACHE_META_KEY, $result ? 1 : 0 );
        update_user_meta( $user_id, self::CACHE_TIME_KEY, time() );

        return $result;
    }

    // ── Chamadas de API ao Servidor de Licenças ───────────────────────────────

    /**
     * Consulta o servidor externo para verificar se a licença é ativa.
     */
    private static function verify_on_server( string $key, string $server_url ): bool {
        $clean_domain = strtolower( preg_replace( '/^https?:\/\//i', '', get_site_url() ) );
        $clean_domain = explode( '/', $clean_domain )[0];
        $clean_domain = explode( ':', $clean_domain )[0];

        $response = wp_remote_post( rtrim( $server_url, '/' ) . '/api/verify.php', [
            'body'    => [
                'license_key' => trim( $key ),
                'domain'      => $clean_domain,
            ],
            'timeout' => 15,
        ] );

        if ( is_wp_error( $response ) ) {
            // Em caso de instabilidade temporária de rede, preserva o status do banco
            $prev = get_user_meta( get_current_user_id(), self::CACHE_META_KEY, true );
            return ( $prev === '1' || $prev === 1 );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        return ( $code === 200 && ! empty( $body['success'] ) );
    }

    /**
     * Ativa a licença no servidor externo (chamado via AJAX).
     */
    public static function activate_license( string $key, string $server_url ): array {
        $key          = trim( $key );
        $clean_domain = strtolower( preg_replace( '/^https?:\/\//i', '', get_site_url() ) );
        $clean_domain = explode( '/', $clean_domain )[0];
        $clean_domain = explode( ':', $clean_domain )[0];

        if ( empty( $server_url ) ) {
            $server_url = self::DEFAULT_SERVER;
        }

        if ( empty( $key ) ) {
            return [ 'success' => false, 'message' => 'Chave de licença não pode ser vazia.' ];
        }

        $response = wp_remote_post( rtrim( $server_url, '/' ) . '/api/activate.php', [
            'body'    => [
                'license_key' => $key,
                'domain'      => $clean_domain,
            ],
            'timeout' => 15,
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'message' => 'Erro de rede: ' . $response->get_error_message() ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code === 200 && ! empty( $body['success'] ) ) {
            // Salvar a nova chave ativada nas configurações do plugin (substitui qualquer chave anterior)
            $opts                = WPAIP_Settings::get_options();
            $opts['license_key'] = WPAIP_Security::encrypt( $key );
            update_option( WPAIP_Settings::OPTION_KEY, $opts );

            // Limpar cache de TODOS os usuários admin e transient de updates para refletir nova chave imediatamente
            $admin_users = get_users( [ 'role__in' => [ 'administrator', 'editor' ], 'fields' => 'ID' ] );
            foreach ( $admin_users as $uid ) {
                update_user_meta( (int) $uid, self::CACHE_META_KEY, 1 );
                update_user_meta( (int) $uid, self::CACHE_TIME_KEY, time() );
            }
            if ( class_exists( 'WPAIP_Updater' ) ) {
                WPAIP_Updater::clear_cache();
            }

            return [ 'success' => true, 'message' => $body['message'] ?? 'Licença ativada com sucesso!' ];
        }

        $msg = $body['message'] ?? ( 'Erro HTTP ' . $code );
        return [ 'success' => false, 'message' => $msg ];
    }

    /**
     * Endpoint AJAX para ativar licença diretamente da página de paywall.
     */
    public static function ajax_activate_paywall_license(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Sem permissão para ativar licença neste site.' ], 403 );
            return;
        }

        // Verificação de nonce com resposta JSON (não mata a requisição com -1)
        $nonce = sanitize_text_field( $_POST['nonce'] ?? '' );
        if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'wpaip_paywall_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Sessão expirada. Recarregue a página e tente novamente.' ] );
            return;
        }

        $key = trim( sanitize_text_field( $_POST['license_key'] ?? '' ) );
        if ( empty( $key ) ) {
            wp_send_json_error( [ 'message' => 'Por favor, informe uma chave de licença válida.' ] );
            return;
        }

        $server_url = WPAIP_Settings::get( 'license_server_url', self::DEFAULT_SERVER );
        if ( empty( $server_url ) ) {
            $server_url = self::DEFAULT_SERVER;
        }

        $result = self::activate_license( $key, $server_url );

        if ( $result['success'] ) {
            wp_send_json_success( $result );
        } else {
            wp_send_json_error( $result );
        }
    }

    /**
     * Limpa o cache do usuário e força status bloqueado (0).
     */
    public static function clear_cache( int $user_id = 0 ): void {
        if ( ! $user_id ) {
            $user_id = get_current_user_id();
        }
        if ( $user_id ) {
            delete_user_meta( $user_id, self::CACHE_META_KEY );
            delete_user_meta( $user_id, self::CACHE_TIME_KEY );
        }
    }

    public static function invalidate_cache( int $user_id = 0 ): void {
        self::clear_cache( $user_id );
    }

    // ── Página de bloqueio ────────────────────────────────────────────────────

    /**
     * Retorna a URL de checkout no servidor de licenças configurado.
     */
    public static function get_checkout_url(): string {
        $server_url = WPAIP_Settings::get( 'license_server_url', self::DEFAULT_SERVER );

        return rtrim( $server_url ?: self::DEFAULT_SERVER, '/' ) . '/checkout.php';
    }

    public static function render_blocked_page(): void {
        $payment_link = esc_url( self::get_checkout_url() );
        require_once WPAIP_PLUGIN_DIR . 'admin/views/paywall-page.php';
    }
}
