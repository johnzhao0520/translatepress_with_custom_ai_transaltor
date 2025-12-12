<?php


if ( !defined('ABSPATH' ) )
    exit();

class TRP_Machine_Translation_Tab {

    private $settings;

    public function __construct( $settings ) {

        $this->settings = $settings;

        add_action( 'plugins_loaded', array( $this, 'add_upsell_filter' ) );
        add_filter( 'trp_machine_translate_slug', array( $this, 'add_enable_auto_translate_slug_filter' ) );
        add_action( 'wp_ajax_test_api_key', array( $this, 'test_api_key' ) );
		add_action( 'wp_ajax_trp_check_api_balance', array( $this, 'check_api_balance' ) );
		add_action( 'wp_ajax_trp_save_balance_email', array( $this, 'save_balance_email_ajax' ) );
		add_action( 'wp_ajax_trp_test_balance_email', array( $this, 'test_balance_email' ) );
		add_action( 'admin_post_trp_save_balance_email', array( $this, 'save_balance_email' ) );
		add_action( 'admin_notices', array( $this, 'show_balance_alert_notice' ) );
		add_action( 'admin_init', array( $this, 'maybe_check_balance_background' ) );
    }

    /*
    * Add new tab to TP settings
    *
    * Hooked to trp_settings_tabs
    */
    public function add_tab_to_navigation( $tabs ){
        $tab = array(
            'name'  => __( 'Automatic Translation', 'translatepress-multilingual' ),
            'url'   => admin_url( 'admin.php?page=trp_machine_translation' ),
            'page'  => 'trp_machine_translation'
        );

        array_splice( $tabs, 2, 0, array( $tab ) );

        return $tabs;
    }

    /*
    * Add submenu for advanced page tab
    *
    * Hooked to admin_menu
    */
    public function add_submenu_page() {
        add_submenu_page( 'TRPHidden', 'TranslatePress Automatic Translation', 'TRPHidden', apply_filters( 'trp_settings_capability', 'manage_options' ), 'trp_machine_translation', array( $this, 'machine_translation_page_content' ) );
        add_submenu_page( 'TRPHidden', 'TranslatePress Test Automatic Translation API', 'TRPHidden', apply_filters( 'trp_settings_capability', 'manage_options' ), 'trp_test_machine_api', array( $this, 'test_api_page_content' ) );
    }

    /**
    * Register setting
    *
    * Hooked to admin_init
    */
    public function register_setting(){
        register_setting( 'trp_machine_translation_settings', 'trp_machine_translation_settings', array( $this, 'sanitize_settings' ) );
    }

    /**
    * Output admin notices after saving settings.
    */
    public function admin_notices(){
        if( isset( $_GET['page'] ) && $_GET['page'] == 'trp_machine_translation' )
            settings_errors();
    }

    /*
    * Sanitize settings
    */
    public function sanitize_settings($mt_settings ){

        $free_version = !class_exists( 'TRP_Handle_Included_Addons' );
        $seo_pack_active = class_exists( 'TRP_IN_Seo_Pack');

        $settings = array();
        $machine_translation_keys = array( 'machine-translation', 'translation-engine', 'google-translate-key', 'deepl-api-type', 'deepl-api-key', 'block-crawlers', 'automatically-translate-slug', 'machine_translation_limit', 'machine_translation_log', 'machine_translation_limit_enabled' );
        foreach( $machine_translation_keys as $key ){
            if( isset( $mt_settings[$key] ) ){
                $settings[$key] = $mt_settings[$key];
            }
        }

        if( !empty( $settings['machine-translation'] ) ) {
            $settings['machine-translation'] = sanitize_text_field( $settings['machine-translation'] );
        }else
            $settings['machine-translation'] = 'no';

        if( !empty( $settings['translation-engine'] ) )
            $settings['translation-engine'] = sanitize_text_field( $settings['translation-engine']  );
        else
            $settings['translation-engine'] = 'google_translate_v2';

        if($settings['translation-engine'] == 'deepl_upsell' && !class_exists( 'TRP_DeepL' ) && !class_exists( 'TRP_IN_DeepL' )){
            $settings['translation-engine'] = 'google_translate_v2';
        }

        if( !empty( $settings['block-crawlers'] ) )
            $settings['block-crawlers'] = sanitize_text_field( $settings['block-crawlers']  );
        else
            $settings['block-crawlers'] = 'no';

        if( !empty( $settings['machine_translation_limit_enabled'] ) )
            $settings['machine_translation_limit_enabled'] = sanitize_text_field( $settings['machine_translation_limit_enabled'] );
        else
            $settings['machine_translation_limit_enabled'] = 'no';

        if( $free_version || !$seo_pack_active ){
            $mt_settings_option = get_option( 'trp_machine_translation_settings' );
            if( isset( $mt_settings_option['automatically-translate-slug'] ) ){
                $settings['automatically-translate-slug'] = $mt_settings_option['automatically-translate-slug'];
            }
        }
        else{
            if( !empty( $settings['automatically-translate-slug'] ) )
                $settings['automatically-translate-slug'] = sanitize_text_field( $settings['automatically-translate-slug'] );
            else
                $settings['automatically-translate-slug'] = 'no';
        }

        if (  isset ( $_POST['option_page'] ) &&
            $_POST['option_page'] === 'trp_machine_translation_settings' &&
            current_user_can( apply_filters( 'trp_translating_capability', 'manage_options' ) ) )
        {
            $db_stored_data = get_option( 'trp_db_stored_data', array() );
            unset( $db_stored_data['trp_mt_supported_languages'][ $settings['translation-engine'] ]['last-checked'] );
            update_option( 'trp_db_stored_data', $db_stored_data );
        }

        return apply_filters( 'trp_machine_translation_sanitize_settings', $settings, $mt_settings );
    }

    /*
    * Automatic Translation
    */
    public function machine_translation_page_content(){
        $trp                       = TRP_Translate_Press::get_trp_instance();

        $machine_translator_logger = $trp->get_component( 'machine_translator_logger' );
        $machine_translator_logger->maybe_reset_counter_date();

        $machine_translator        = $trp->get_component( 'machine_translator' );

        require_once TRP_PLUGIN_DIR . 'partials/machine-translation-settings-page.php';
    }

    /**
    * Test selected API functionality
    */
    public function test_api_page_content(){
        require_once TRP_PLUGIN_DIR . 'partials/test-api-settings-page.php';
    }

    public function load_engines(){
	    include_once TRP_PLUGIN_DIR . 'includes/mtapi/functions.php';
	    include_once TRP_PLUGIN_DIR . 'includes/mtapi/class-mtapi-machine-translator.php';

        include_once TRP_PLUGIN_DIR . 'includes/google-translate/functions.php';
        include_once TRP_PLUGIN_DIR . 'includes/google-translate/class-google-translate-v2-machine-translator.php';
    }

    public function get_active_engine( ){
        // This $default is just a fail safe. Should never be used. The real default is set in TRP_Settings->set_options function
        $default = 'TRP_MTAPI_Machine_Translator';

        if( empty( $this->settings['trp_machine_translation_settings']['translation-engine'] ) )
            $value = $default;
        else {
            $deepl_class_name = class_exists('TRP_IN_Deepl_Machine_Translator' ) ? 'TRP_IN_Deepl_Machine_Translator' : 'TRP_Deepl_Machine_Translator';
            $existing_engines = apply_filters('trp_automatic_translation_engines_classes', array(
                'mtapi' => 'TRP_MTAPI_Machine_Translator',
                'google_translate_v2' => 'TRP_Google_Translate_V2_Machine_Translator',
                'deepl'               => $deepl_class_name
            ));

            $value = ( isset( $existing_engines[$this->settings['trp_machine_translation_settings']['translation-engine']] ) ) ? $existing_engines[$this->settings['trp_machine_translation_settings']['translation-engine']] : '';

            if( !class_exists( $value ) ) {
                $value = $default; //something is wrong if it reaches this
            }
        }

        return new $value( $this->settings );
    }

    public function add_upsell_filter(){
        if( !class_exists( 'TRP_DeepL' ) && !class_exists( 'TRP_IN_DeepL' ) )
            add_filter( 'trp_machine_translation_engines', [ $this, 'translation_engines_upsell' ], 20 );
    }

    public function translation_engines_upsell( $engines ){
        $engines[] = array( 'value' => 'deepl_upsell', 'label' => __( 'DeepL', 'translatepress-multilingual' ) );

        return $engines;
    }


    public function add_enable_auto_translate_slug_filter( $allow ){
        if( !empty( $this->settings['trp_machine_translation_settings']['machine-translation'] ) &&
            $this->settings['trp_machine_translation_settings']['machine-translation'] == 'yes' &&
            isset( $this->settings['trp_machine_translation_settings']['automatically-translate-slug'] ) &&
            $this->settings['trp_machine_translation_settings']['automatically-translate-slug'] == 'yes'
        ){
            $allow = true;
        }
        return $allow;
    }

    public function display_unsupported_languages(){
        $trp = TRP_Translate_Press::get_trp_instance();
        $machine_translator = $trp->get_component( 'machine_translator' );
        $trp_languages = $trp->get_component( 'languages' );

        $correct_key = $machine_translator->is_correct_api_key();
        $display_recheck_button = false;

        if ( 'yes' === $this->settings['trp_machine_translation_settings']['machine-translation'] &&
            !empty( $machine_translator->get_api_key() ) &&
            !$machine_translator->check_languages_availability($this->settings['translation-languages']) &&
            $correct_key != null
        ){
            $display_recheck_button = true;
            $language_names = $trp_languages->get_language_names( $this->settings['translation-languages'], 'english_name' );

            ?>
            <div class="trp-settings-container" id="trp_unsupported_languages">
                <h3 class="trp-settings-primary-heading"><?php esc_html_e( 'Unsupported languages', 'translatepress-multilingual' ); ?></h3>
                <div class="trp-settings-separator"></div>

                <ul class="trp-unsupported-languages">
                    <?php
                    foreach ( $this->settings['translation-languages'] as $language_code ) {
                        if ( !$machine_translator->check_languages_availability( array( $language_code ) ) ) {
                            echo '<li class="trp-primary-text-bold">' . esc_html( $language_names[$language_code] ) . '</li>';
                            echo '<div class="trp-settings-separator" style="width: 65%;"></div>';
                        }
                    }
                    ?>
                </ul>
                <p class="trp-primary-text">
                    <?php echo wp_kses( __( 'The selected automatic translation engine does not provide support for these languages.<br>You can still manually translate pages in these languages using the Translation Editor.', 'translatepress-multilingual' ), array( 'br' => array() ) ); ?>
                </p>

            </div>

            <?php
        }
    }

    public function test_api_key(){
        check_ajax_referer( 'trp_test_api_nonce', 'security' );

        $trp                = TRP_Translate_Press::get_trp_instance();
        $machine_translator = $trp->get_component( 'machine_translator' );

        $response           = $machine_translator->test_request();

        if ( is_wp_error( $response ) ) {
            wp_send_json_error([
                'message' => esc_html__('API key validation failed.', 'translatepress-multilingual'),
                'error'   => $response->get_error_message()
            ]);
        }

        ob_start();
        print_r( $response );
        $full_response = ob_get_clean();

        wp_send_json_success([
            'message'      => esc_html__('API key verification was successful.', 'translatepress-multilingual'),
            'response'     => $response,
            'raw_response' => $full_response
        ]);
    }

	public function check_api_balance(){
		check_ajax_referer( 'trp_test_api_nonce', 'security' );

		$engine = isset( $this->settings['trp_machine_translation_settings']['translation-engine'] ) ? $this->settings['trp_machine_translation_settings']['translation-engine'] : '';
		if ( $engine !== 'deepl' ) {
			wp_send_json_error( array( 'message' => __( 'Balance is available only for DeepL engine.', 'translatepress-multilingual' ) ) );
		}

		$api_key = isset( $this->settings['trp_machine_translation_settings']['deepl-api-key'] ) ? $this->settings['trp_machine_translation_settings']['deepl-api-key'] : '';
		if ( empty( $api_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter your DeepL API key.', 'translatepress-multilingual' ) ) );
		}

		$base_url = 'https://new-apis.zeabur.app';

		$now   = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
		$start = ( clone $now )->modify( '-100 days' );
		$start_date = $start->format( 'Y-m-d' );
		$end_date   = $now->format( 'Y-m-d' );

		$subscription_url = rtrim( $base_url, '/' ) . '/v1/dashboard/billing/subscription';
		$usage_url        = rtrim( $base_url, '/' ) . '/v1/dashboard/billing/usage?start_date=' . $start_date . '&end_date=' . $end_date;

		$headers = array(
			'Authorization' => 'Bearer ' . $api_key,
			'Accept'       => 'application/json',
		);

		$subscription = wp_remote_get( $subscription_url, array( 'timeout' => 20, 'headers' => $headers ) );
		if ( is_wp_error( $subscription ) ) {
			wp_send_json_error( array( 'message' => $subscription->get_error_message() ) );
		}
		$status = wp_remote_retrieve_response_code( $subscription );
		if ( $status < 200 || $status >= 300 ) {
			wp_send_json_error( array( 'message' => sprintf( __( 'Subscription HTTP status: %d', 'translatepress-multilingual' ), $status ) ) );
		}
		$subscription_body = json_decode( wp_remote_retrieve_body( $subscription ), true );
		$hard_limit_usd = isset( $subscription_body['hard_limit_usd'] ) ? floatval( $subscription_body['hard_limit_usd'] ) : null;
		if ( $hard_limit_usd === null ) {
			wp_send_json_error( array( 'message' => __( 'Invalid subscription response.', 'translatepress-multilingual' ) ) );
		}

		$usage = wp_remote_get( $usage_url, array( 'timeout' => 20, 'headers' => $headers ) );
		if ( is_wp_error( $usage ) ) {
			wp_send_json_error( array( 'message' => $usage->get_error_message() ) );
		}
		$usage_status = wp_remote_retrieve_response_code( $usage );
		if ( $usage_status < 200 || $usage_status >= 300 ) {
			wp_send_json_error( array( 'message' => sprintf( __( 'Usage HTTP status: %d', 'translatepress-multilingual' ), $usage_status ) ) );
		}
		$usage_body = json_decode( wp_remote_retrieve_body( $usage ), true );
		$total_usage_cents = isset( $usage_body['total_usage'] ) ? floatval( $usage_body['total_usage'] ) : null;
		if ( $total_usage_cents === null ) {
			wp_send_json_error( array( 'message' => __( 'Invalid usage response.', 'translatepress-multilingual' ) ) );
		}

		$used_usd      = round( $total_usage_cents / 100, 6 );
		$remaining_usd = round( $hard_limit_usd - $used_usd, 6 );
		$unlimited     = ( $hard_limit_usd >= 100000000 );

		if ( !$unlimited ) {
			$this->maybe_send_balance_alert( $api_key, $remaining_usd );
		}

		wp_send_json_success( array(
			'base_url'      => $base_url,
			'total_usd'     => $unlimited ? '无限' : $hard_limit_usd,
			'used_usd'      => $unlimited ? '不计算' : $used_usd,
			'remaining_usd' => $unlimited ? '无限' : max( $remaining_usd, 0 ),
		) );
	}

	/**
	 * AJAX: Save balance alert email without redirect
	 */
	public function save_balance_email_ajax(){
		check_ajax_referer( 'trp_save_balance_email_action', 'security' );
		if ( ! current_user_can( apply_filters( 'trp_settings_capability', 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to perform this action.', 'translatepress-multilingual' ) ), 403 );
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( empty( $email ) || ! is_email( $email ) ) {
			$email = get_option( 'admin_email' );
		}
		update_option( 'trp_balance_alert_email', $email );
		wp_send_json_success( array( 'message' => esc_html__( 'Email saved.', 'translatepress-multilingual' ) ) );
	}

	/**
	 * Save balance alert email from settings page form.
	 */
	public function save_balance_email(){
		if ( ! current_user_can( apply_filters( 'trp_settings_capability', 'manage_options' ) ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'translatepress-multilingual' ) );
		}
		check_admin_referer( 'trp_save_balance_email_action', 'trp_save_balance_email_nonce' );

		$email = isset( $_POST['trp_balance_alert_email'] ) ? sanitize_email( wp_unslash( $_POST['trp_balance_alert_email'] ) ) : '';
		if ( empty( $email ) || ! is_email( $email ) ) {
			$email = get_option( 'admin_email' );
		}
		update_option( 'trp_balance_alert_email', $email );

		$redirect = add_query_arg(
			array(
				'page'            => 'trp_machine_translation',
				'trp_email_saved' => '1',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Store balance alert data if remaining balance is below $20 (shown continuously).
	 *
	 * @param string $api_key
	 * @param float  $remaining_usd
	 */
	private function maybe_send_balance_alert( $api_key, $remaining_usd ){
		if ( ! is_numeric( $remaining_usd ) ) {
			return;
		}
		if ( (float) $remaining_usd >= 20 ) {
			// Clear any existing alert
			delete_option( 'trp_balance_alert_data' );
			return;
		}

		// Store alert data to be shown in admin notices (will show on every page load)
		$alert_data = array(
			'remaining_usd' => (float) $remaining_usd,
			'api_key_hash' => md5( (string) $api_key ),
			'timestamp' => current_time( 'mysql' ),
		);
		update_option( 'trp_balance_alert_data', $alert_data );
	}

	/**
	 * Show balance alert as an admin notice (persistent until balance is recharged)
	 */
	public function show_balance_alert_notice(){
		if ( ! current_user_can( apply_filters( 'trp_settings_capability', 'manage_options' ) ) ) {
			return;
		}

		$alert_data = get_option( 'trp_balance_alert_data', false );
		if ( ! $alert_data || empty( $alert_data['remaining_usd'] ) ) {
			return;
		}

		$remaining_usd = (float) $alert_data['remaining_usd'];

		// Display prominent admin notice on all admin pages
		$settings_url = admin_url( 'admin.php?page=trp_machine_translation' );
		?>
		<div class="notice notice-error" style="border-left-color: #dc3232; border-left-width: 4px; padding: 12px 15px;">
			<h3 style="margin: 0.5em 0; font-size: 14px;">
				⚠️ <?php esc_html_e( 'TranslatePress API Key 余额不足', 'translatepress-multilingual' ); ?>
			</h3>
			<p style="margin: 0.5em 0; font-size: 13px;">
				<?php 
				echo wp_kses(
					sprintf(
						__( '您的 API Key 剩余额度为 <strong style="color: #dc3232;">%.2f USD</strong>。请及时充值以避免自动翻译服务中断。', 'translatepress-multilingual' ),
						$remaining_usd
					),
					array( 'strong' => array( 'style' => array() ) )
				); 
				?>
			</p>
			<p style="margin: 0.5em 0;">
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-primary">
					<?php esc_html_e( '查看余额详情', 'translatepress-multilingual' ); ?>
				</a>
				<a href="https://pay.artseo.cn/" class="button button-secondary" target="_blank" rel="noopener">
					<?php esc_html_e( '前往充值', 'translatepress-multilingual' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * AJAX: Test balance alert notification (uses real balance data or creates test)
	 */
	public function test_balance_email(){
		check_ajax_referer( 'trp_test_api_nonce', 'security' );
		if ( ! current_user_can( apply_filters( 'trp_settings_capability', 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to perform this action.', 'translatepress-multilingual' ) ), 403 );
		}

		// Check if we have real balance data
		$alert_data = get_option( 'trp_balance_alert_data', false );
		
		if ( $alert_data && isset( $alert_data['remaining_usd'] ) ) {
			// Use real balance data
			$remaining_usd = (float) $alert_data['remaining_usd'];
			if ( $remaining_usd < 20 ) {
				wp_send_json_success( array( 
					'message' => sprintf( 
						__( '当前余额为 %.2f USD，低于 20 USD。通知横幅已启用，请刷新页面查看后台顶部的红色提醒横幅。', 'translatepress-multilingual' ),
						$remaining_usd
					)
				) );
			} else {
				wp_send_json_success( array( 
					'message' => sprintf( 
						__( '当前余额为 %.2f USD，高于 20 USD。无需显示提醒。如需测试通知效果，请先在设置中将余额降至 20 USD 以下。', 'translatepress-multilingual' ),
						$remaining_usd
					)
				) );
			}
		} else {
			// No real data, create a test alert with low balance
			$test_alert_data = array(
				'remaining_usd' => 15.50,
				'api_key_hash' => md5( 'test_api_key_' . time() ),
				'timestamp' => current_time( 'mysql' ),
			);
			update_option( 'trp_balance_alert_data', $test_alert_data );
			
			wp_send_json_success( array( 
				'message' => __( '测试通知已创建（余额 15.50 USD），请刷新页面查看后台顶部的红色提醒横幅。', 'translatepress-multilingual' )
			) );
		}
	}

	/**
	 * Log email debug information
	 */
	private function log_email_debug( $message ){
		$log = get_option( 'trp_balance_email_debug_log', array() );
		$log[] = array(
			'time' => current_time( 'mysql' ),
			'message' => $message
		);
		// Keep only last 50 entries
		$log = array_slice( $log, -50 );
		update_option( 'trp_balance_email_debug_log', $log );
	}

	/**
	 * Auto-check balance every 5 hours when admin pages are loaded
	 * (except on Automatic Translation page where it always checks)
	 */
	public function maybe_check_balance_background(){
		if ( ! current_user_can( apply_filters( 'trp_settings_capability', 'manage_options' ) ) ) {
			return;
		}

		// Skip on Automatic Translation page - it has its own real-time check via AJAX
		if ( isset( $_GET['page'] ) && $_GET['page'] === 'trp_machine_translation' ) {
			return;
		}

		// Check if deepl is active engine
		$engine = isset( $this->settings['trp_machine_translation_settings']['translation-engine'] ) ? $this->settings['trp_machine_translation_settings']['translation-engine'] : '';
		if ( $engine !== 'deepl' ) {
			return;
		}

		// Check if API key exists
		$api_key = isset( $this->settings['trp_machine_translation_settings']['deepl-api-key'] ) ? $this->settings['trp_machine_translation_settings']['deepl-api-key'] : '';
		if ( empty( $api_key ) ) {
			return;
		}

		// Check if we need to query (every 5 hours)
		$last_check = get_option( 'trp_balance_last_check_time', 0 );
		$current_time = time();
		$five_hours = 5 * HOUR_IN_SECONDS;

		if ( ( $current_time - $last_check ) < $five_hours ) {
			return; // Not time yet
		}

		// Update last check time
		update_option( 'trp_balance_last_check_time', $current_time );

		// Perform balance check
		$this->check_balance_background( $api_key );
	}

	/**
	 * Background balance check (no AJAX)
	 */
	private function check_balance_background( $api_key ){
		$base_url = 'https://new-apis.zeabur.app';

		$now   = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
		$start = ( clone $now )->modify( '-100 days' );
		$start_date = $start->format( 'Y-m-d' );
		$end_date   = $now->format( 'Y-m-d' );

		$subscription_url = rtrim( $base_url, '/' ) . '/v1/dashboard/billing/subscription';
		$usage_url        = rtrim( $base_url, '/' ) . '/v1/dashboard/billing/usage?start_date=' . $start_date . '&end_date=' . $end_date;

		$headers = array(
			'Authorization' => 'Bearer ' . $api_key,
			'Accept'       => 'application/json',
		);

		// Get subscription
		$subscription = wp_remote_get( $subscription_url, array( 'timeout' => 20, 'headers' => $headers ) );
		if ( is_wp_error( $subscription ) ) {
			return;
		}
		$status = wp_remote_retrieve_response_code( $subscription );
		if ( $status < 200 || $status >= 300 ) {
			return;
		}
		$subscription_body = json_decode( wp_remote_retrieve_body( $subscription ), true );
		$hard_limit_usd = isset( $subscription_body['hard_limit_usd'] ) ? floatval( $subscription_body['hard_limit_usd'] ) : null;
		if ( $hard_limit_usd === null ) {
			return;
		}

		// Get usage
		$usage = wp_remote_get( $usage_url, array( 'timeout' => 20, 'headers' => $headers ) );
		if ( is_wp_error( $usage ) ) {
			return;
		}
		$usage_status = wp_remote_retrieve_response_code( $usage );
		if ( $usage_status < 200 || $usage_status >= 300 ) {
			return;
		}
		$usage_body = json_decode( wp_remote_retrieve_body( $usage ), true );
		$total_usage_cents = isset( $usage_body['total_usage'] ) ? floatval( $usage_body['total_usage'] ) : null;
		if ( $total_usage_cents === null ) {
			return;
		}

		$used_usd      = round( $total_usage_cents / 100, 6 );
		$remaining_usd = round( $hard_limit_usd - $used_usd, 6 );
		$unlimited     = ( $hard_limit_usd >= 100000000 );

		if ( !$unlimited ) {
			$this->maybe_send_balance_alert( $api_key, $remaining_usd );
		}
	}

}
