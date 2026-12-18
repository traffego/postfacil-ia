<?php
/**
 * Integração com o sistema nativo de atualizações do WordPress via Servidor de Licenças.
 * Exibe aviso de nova versão na tela Plugins e libera atualização com 1 clique
 * quando a licença está ativa.
 */
defined( 'ABSPATH' ) || exit;

class WPAIP_Updater {

    const TRANSIENT_KEY = 'wpaip_plugin_update_info';
    const CACHE_HOURS   = 6;

    public static function init(): void {
        if ( ! is_admin() ) {
            return;
        }

        $basename = self::get_plugin_basename();

        add_filter( 'pre_set_site_transient_update_plugins', [ __CLASS__, 'inject_update' ] );
        add_filter( 'plugins_api', [ __CLASS__, 'plugin_info' ], 20, 3 );
        add_filter( 'upgrader_source_selection', [ __CLASS__, 'ensure_plugin_directory_name' ], 10, 4 );
        add_action( 'upgrader_process_complete', [ __CLASS__, 'on_upgrade_complete' ], 10, 2 );
        add_action( 'load-update-core.php', [ __CLASS__, 'maybe_force_refresh' ] );
        add_action( 'in_plugin_update_message-' . $basename, [ __CLASS__, 'render_update_notice' ], 10, 2 );
    }

    /**
     * Retorna o basename do arquivo principal do plugin (ex.: postfacil-ia/wp-ai-publisher.php).
     */
    public static function get_plugin_basename(): string {
        $file = defined( 'WPAIP_PLUGIN_FILE' ) ? WPAIP_PLUGIN_FILE : ( WPAIP_PLUGIN_DIR . 'wp-ai-publisher.php' );

        return plugin_basename( $file );
    }

    /**
     * Retorna o slug da pasta do plugin.
     */
    public static function get_plugin_slug(): string {
        return dirname( self::get_plugin_basename() );
    }

    /**
     * Limpa o cache de checagem de atualização.
     */
    public static function clear_cache(): void {
        delete_site_transient( self::TRANSIENT_KEY );
    }

    /**
     * Limpa o cache quando o administrador clica em "Verificar novamente".
     */
    public static function maybe_force_refresh(): void {
        if ( ! empty( $_GET['force-check'] ) ) {
            self::clear_cache();
        }
    }

    /**
     * Limpa o cache após concluir uma atualização.
     */
    public static function on_upgrade_complete( object $upgrader, array $options ): void {
        if ( ( $options['action'] ?? '' ) !== 'update' || ( $options['type'] ?? '' ) !== 'plugin' ) {
            return;
        }

        $basename = self::get_plugin_basename();
        $plugins  = (array) ( $options['plugins'] ?? [] );
        if ( in_array( $basename, $plugins, true ) ) {
            self::clear_cache();
        }
    }

    /**
     * Garante que a pasta extraída no update tenha o mesmo slug da instalação atual.
     */
    public static function ensure_plugin_directory_name( string $source, string $remote_source, object $upgrader, array $hook_extra = [] ): string {
        global $wp_filesystem;

        $basename = self::get_plugin_basename();
        if ( ( $hook_extra['plugin'] ?? '' ) !== $basename ) {
            return $source;
        }

        $expected_slug    = self::get_plugin_slug();
        $corrected_source = trailingslashit( $remote_source ) . $expected_slug;

        if ( trailingslashit( $source ) === trailingslashit( $corrected_source ) ) {
            return $source;
        }

        if ( is_object( $wp_filesystem ) && $wp_filesystem->move( $source, $corrected_source, true ) ) {
            return trailingslashit( $corrected_source );
        }

        return $source;
    }

    /**
     * Injeta atualização disponível ou estado atual no transient padrão de plugins do WordPress.
     */
    public static function inject_update( mixed $transient ): mixed {
        if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
            return $transient;
        }

        $info = self::fetch_remote_info();
        if ( empty( $info ) || empty( $info['version'] ) ) {
            return $transient;
        }

        $basename = self::get_plugin_basename();
        $slug     = self::get_plugin_slug();
        $package  = ! empty( $info['license_active'] ) ? (string) ( $info['download_url'] ?? '' ) : '';

        $item = (object) [
            'id'           => $basename,
            'slug'         => $slug,
            'plugin'       => $basename,
            'new_version'  => (string) $info['version'],
            'url'          => (string) ( $info['homepage'] ?? '' ),
            'package'      => $package,
            'requires'     => (string) ( $info['requires'] ?? '6.0' ),
            'tested'       => (string) ( $info['tested'] ?? '6.8' ),
            'requires_php' => (string) ( $info['requires_php'] ?? '8.1' ),
        ];

        if ( version_compare( (string) $info['version'], WPAIP_VERSION, '>' ) ) {
            $transient->response[ $basename ] = $item;
            unset( $transient->no_update[ $basename ] );
        } else {
            $transient->no_update[ $basename ] = $item;
            unset( $transient->response[ $basename ] );
        }

        return $transient;
    }

    /**
     * Popula o modal "Ver detalhes da versão" nativo do WordPress.
     */
    public static function plugin_info( mixed $result, string $action, object $args ): mixed {
        if ( $action !== 'plugin_information' ) {
            return $result;
        }

        $slug = self::get_plugin_slug();
        if ( empty( $args->slug ) || $args->slug !== $slug ) {
            return $result;
        }

        $info = self::fetch_remote_info();
        if ( empty( $info ) ) {
            return $result;
        }

        $sections = (array) ( $info['sections'] ?? [] );

        return (object) [
            'name'          => (string) ( $info['name'] ?? 'WP AI Publisher' ),
            'slug'          => $slug,
            'version'       => (string) ( $info['version'] ?? WPAIP_VERSION ),
            'author'        => (string) ( $info['author'] ?? 'Use Tecnologia' ),
            'homepage'      => (string) ( $info['homepage'] ?? '' ),
            'requires'      => (string) ( $info['requires'] ?? '6.0' ),
            'tested'        => (string) ( $info['tested'] ?? '6.8' ),
            'requires_php'  => (string) ( $info['requires_php'] ?? '8.1' ),
            'last_updated'  => (string) ( $info['last_updated'] ?? '' ),
            'download_link' => ! empty( $info['license_active'] ) ? (string) ( $info['download_url'] ?? '' ) : '',
            'sections'      => [
                'description' => (string) ( $sections['description'] ?? '' ),
                'changelog'   => (string) ( $sections['changelog'] ?? '' ),
            ],
        ];
    }

    /**
     * Exibe aviso claro caso exista atualização e a licença esteja inativa/ausente.
     */
    public static function render_update_notice( array $plugin_data, object $response ): void {
        if ( ! empty( $response->package ) ) {
            return;
        }

        $settings_url = admin_url( 'admin.php?page=' . WPAIP_SLUG );
        printf(
            ' <br><strong>%s</strong> <a href="%s">%s</a>',
            esc_html__( 'Licença inativa ou ausente neste domínio.', 'wp-ai-publisher' ),
            esc_url( $settings_url ),
            esc_html__( 'Ative ou renove sua assinatura para liberar a atualização automática.', 'wp-ai-publisher' )
        );
    }

    /**
     * Consulta o servidor de licenças (com cache em site_transient).
     */
    private static function fetch_remote_info(): ?array {
        $force  = ! empty( $_GET['force-check'] );
        $cached = get_site_transient( self::TRANSIENT_KEY );

        if ( ! $force && is_array( $cached ) ) {
            return ! empty( $cached['error'] ) ? null : $cached;
        }

        $server_url = WPAIP_Settings::get( 'license_server_url', WPAIP_Paywall::DEFAULT_SERVER );
        if ( empty( $server_url ) ) {
            $server_url = WPAIP_Paywall::DEFAULT_SERVER;
        }

        $license_key  = trim( WPAIP_Security::decrypt( WPAIP_Settings::get( 'license_key', '' ) ) );
        $clean_domain = strtolower( preg_replace( '/^https?:\/\//i', '', get_site_url() ) );
        $clean_domain = explode( '/', $clean_domain )[0];
        $clean_domain = explode( ':', $clean_domain )[0];

        $response = wp_remote_post( rtrim( $server_url, '/' ) . '/api/update-info.php', [
            'body'    => [
                'license_key' => $license_key,
                'domain'      => $clean_domain,
                'version'     => WPAIP_VERSION,
            ],
            'timeout' => 12,
        ] );

        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            set_site_transient( self::TRANSIENT_KEY, [ 'error' => true ], 15 * MINUTE_IN_SECONDS );
            return null;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) || empty( $data['success'] ) || empty( $data['version'] ) ) {
            set_site_transient( self::TRANSIENT_KEY, [ 'error' => true ], 15 * MINUTE_IN_SECONDS );
            return null;
        }

        $ttl = ! empty( $data['license_active'] ) ? ( self::CACHE_HOURS * HOUR_IN_SECONDS ) : ( 30 * MINUTE_IN_SECONDS );
        set_site_transient( self::TRANSIENT_KEY, $data, $ttl );

        return $data;
    }
}
