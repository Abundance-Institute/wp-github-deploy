<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPGD_Settings {

    private const PREFIX = 'wpgd_';

    private const DEFAULTS = [
        'github_token'       => '',
        'github_owner'       => '',
        'github_repo'        => '',
        'github_workflow'    => 'deploy.yml',
        'github_branch'      => 'main',
        'workflow_inputs'    => [],
        'auto_deploy'        => true,
        'debounce_minutes'   => 5,
        'post_types'         => [ 'post', 'page' ],
        'deploy_taxonomies'  => true,
        'deploy_menus'       => true,
        'deploy_options'     => true,
        'deploy_updates'     => false,
        'acf_batch'          => true,
        'acf_batch_delay'    => 10,
        'deploy_history'     => [],
    ];

    private $cache = [];

    public function __construct() {
        // Options are loaded lazily in get() so public/REST requests do not query
        // or unserialize all 16 plugin options on plugins_loaded.
    }

    public function get( string $key, $default = null ) {
        if ( array_key_exists( $key, $this->cache ) ) {
            return $this->cache[ $key ];
        }

        $value = get_option( self::PREFIX . $key, $default ?? ( self::DEFAULTS[ $key ] ?? null ) );
        $this->cache[ $key ] = $value;

        return $value;
    }

    public function set( string $key, $value ): bool {
        $this->cache[ $key ] = $value;
        $autoload = ( $key === 'deploy_history' ) ? false : null;
        return update_option( self::PREFIX . $key, $value, $autoload );
    }

    public function delete( string $key ): bool {
        unset( $this->cache[ $key ] );
        return delete_option( self::PREFIX . $key );
    }

    public function set_defaults(): void {
        foreach ( self::DEFAULTS as $key => $value ) {
            if ( get_option( self::PREFIX . $key ) === false ) {
                $autoload = ( $key === 'deploy_history' ) ? false : true;
                add_option( self::PREFIX . $key, $value, '', $autoload );
            }
        }
    }

    public function get_all(): array {
        $settings = [];
        foreach ( array_keys( self::DEFAULTS ) as $key ) {
            $settings[ $key ] = $this->get( $key );
        }
        return $settings;
    }

    public function update_all( array $settings ): bool {
        $success = true;
        foreach ( $settings as $key => $value ) {
            if ( array_key_exists( $key, self::DEFAULTS ) ) {
                if ( ! $this->set( $key, $value ) ) {
                    $success = false;
                }
            }
        }
        return $success;
    }

    public function encrypt_token( string $token ): string {
        if ( empty( $token ) ) {
            return '';
        }

        $salt = wp_salt( 'auth' );

        if ( function_exists( 'openssl_encrypt' ) ) {
            $key     = hash( 'sha256', $salt, true );
            $methods = openssl_get_cipher_methods( true );

            if ( in_array( 'aes-256-gcm', $methods, true ) ) {
                $iv         = random_bytes( 12 );
                $tag        = '';
                $ciphertext = openssl_encrypt( $token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
                if ( $ciphertext !== false && strlen( $tag ) === 16 ) {
                    return 'v2:' . base64_encode( $iv . $tag . $ciphertext );
                }
            }

            $iv         = random_bytes( 16 );
            $ciphertext = openssl_encrypt( $token, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
            if ( $ciphertext !== false ) {
                $mac_key = hash( 'sha256', 'wpgd-mac:' . $salt, true );
                $mac     = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );
                return 'v1:' . base64_encode( $iv . $mac . $ciphertext );
            }
        }

        return base64_encode( $token );
    }

    public function decrypt_token( string $encrypted ): string {
        if ( empty( $encrypted ) ) {
            return '';
        }

        $salt = wp_salt( 'auth' );

        if ( function_exists( 'openssl_decrypt' ) ) {
            if ( str_starts_with( $encrypted, 'v2:' ) ) {
                $raw = base64_decode( substr( $encrypted, 3 ), true );
                if ( $raw === false || strlen( $raw ) < 28 ) {
                    return '';
                }
                $key        = hash( 'sha256', $salt, true );
                $iv         = substr( $raw, 0, 12 );
                $tag        = substr( $raw, 12, 16 );
                $ciphertext = substr( $raw, 28 );
                $decrypted  = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
                return $decrypted !== false ? $decrypted : '';
            }

            if ( str_starts_with( $encrypted, 'v1:' ) ) {
                $raw = base64_decode( substr( $encrypted, 3 ), true );
                if ( $raw === false || strlen( $raw ) < 48 ) {
                    return '';
                }
                $key        = hash( 'sha256', $salt, true );
                $mac_key    = hash( 'sha256', 'wpgd-mac:' . $salt, true );
                $iv         = substr( $raw, 0, 16 );
                $mac        = substr( $raw, 16, 32 );
                $ciphertext = substr( $raw, 48 );
                $expected   = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );
                if ( ! hash_equals( $expected, $mac ) ) {
                    return '';
                }
                $decrypted = openssl_decrypt( $ciphertext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
                return $decrypted !== false ? $decrypted : '';
            }

            // Legacy format (static MD5 IV, raw salt key): preserved so existing
            // production tokens continue to decrypt seamlessly until re-saved.
            $iv        = substr( md5( $salt ), 0, 16 );
            $decrypted = openssl_decrypt( base64_decode( $encrypted ), 'AES-256-CBC', $salt, 0, $iv );
            return $decrypted !== false ? $decrypted : '';
        }

        return base64_decode( $encrypted );
    }

    public function save_token( string $token ): bool {
        $encrypted = $this->encrypt_token( $token );
        return $this->set( 'github_token', $encrypted );
    }

    public function get_token(): string {
        $encrypted = $this->get( 'github_token' );
        return $this->decrypt_token( $encrypted );
    }

    public function is_configured(): bool {
        return ! empty( $this->get_token() ) 
            && ! empty( $this->get( 'github_owner' ) )
            && ! empty( $this->get( 'github_repo' ) )
            && ! empty( $this->get( 'github_workflow' ) );
    }

    public function get_available_post_types(): array {
        $post_types = get_post_types( [
            'public' => true,
        ], 'objects' );

        $available = [];
        foreach ( $post_types as $slug => $post_type ) {
            if ( $slug === 'attachment' ) {
                continue;
            }
            $available[ $slug ] = $post_type->label;
        }

        return $available;
    }

    public function add_to_history( array $deploy ): void {
        $history = $this->get( 'deploy_history', [] );

        array_unshift( $history, array_merge( [
            'timestamp'        => current_time( 'timestamp', true ),
            'date'             => current_time( 'mysql', true ),
            'timestamp_is_utc' => true,
        ], $deploy ) );

        $history = array_slice( $history, 0, 50 );

        $this->set( 'deploy_history', $history );
    }

    public function get_history( int $limit = 20 ): array {
        $history = $this->get( 'deploy_history', [] );
        $history = $this->normalize_history( $history );
        return array_slice( $history, 0, $limit );
    }

    public function clear_history(): void {
        $this->set( 'deploy_history', [] );
    }

    private function normalize_history( array $history ): array {
        $updated  = false;
        $timezone = wp_timezone();

        foreach ( $history as $index => $deploy ) {
            if ( empty( $deploy['timestamp'] ) ) {
                continue;
            }

            if ( ! isset( $deploy['timestamp_is_utc'] ) || ! $deploy['timestamp_is_utc'] ) {
                $timestamp = (int) $deploy['timestamp'];
                $offset = $timezone->getOffset( new \DateTimeImmutable( '@' . $timestamp ) );
                $timestamp_gmt = $timestamp - $offset;

                $deploy['timestamp'] = $timestamp_gmt;
                $deploy['date'] = gmdate( 'Y-m-d H:i:s', $timestamp_gmt );
                $deploy['timestamp_is_utc'] = true;

                $history[ $index ] = $deploy;
                $updated = true;
            }
        }

        if ( $updated ) {
            $this->set( 'deploy_history', $history );
        }

        return $history;
    }

    public function export(): array {
        $settings = $this->get_all();
        unset( $settings['github_token'] );
        unset( $settings['deploy_history'] );
        
        return $settings;
    }

    public function import( array $settings ): bool {
        unset( $settings['github_token'] );
        unset( $settings['deploy_history'] );
        
        return $this->update_all( $settings );
    }
}

