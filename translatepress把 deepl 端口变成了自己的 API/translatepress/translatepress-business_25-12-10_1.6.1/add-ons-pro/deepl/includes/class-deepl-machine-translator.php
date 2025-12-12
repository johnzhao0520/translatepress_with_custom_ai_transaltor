<?php

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

class TRP_IN_Deepl_Machine_Translator extends TRP_Machine_Translator {
    
    private static $translation_queue = array();
    private static $queue_timer = null;
    private static $queue_last_flush = 0;
    
    public function __construct( $settings ) {
        parent::__construct( $settings );
    }
    
    private function translate_array_with_queue( $new_strings, $target_language_code, $source_language_code ) {
        $queue_key = $source_language_code . '_' . $target_language_code;
        $current_time = microtime( true );
        
        if ( ! isset( self::$translation_queue[$queue_key] ) ) {
            self::$translation_queue[$queue_key] = array(
                'strings' => array(),
                'callbacks' => array(),
                'first_request_time' => $current_time
            );
        }
        
        $request_id = uniqid('req_', true);
        foreach( $new_strings as $key => $string ) {
            $unique_key = $request_id . '|' . $key;
            self::$translation_queue[$queue_key]['strings'][$unique_key] = $string;
            self::$translation_queue[$queue_key]['callbacks'][$unique_key] = array(
                'request_id' => $request_id,
                'original_key' => $key
            );
        }
        
        $queue_wait_ms = apply_filters( 'trp_deepl_queue_wait_ms', 100 );
        $queue_max_size = apply_filters( 'trp_deepl_queue_max_size', 50 );
        $time_since_first = ($current_time - self::$translation_queue[$queue_key]['first_request_time']) * 1000;
        
        $should_flush = false;
        
        if ( count(self::$translation_queue[$queue_key]['strings']) >= $queue_max_size ) {
            $should_flush = true;
        }
        elseif ( $time_since_first >= $queue_wait_ms ) {
            $should_flush = true;
        }
        else {
            usleep( 50000 );
            $time_since_first = (microtime(true) - self::$translation_queue[$queue_key]['first_request_time']) * 1000;
            if ( $time_since_first >= $queue_wait_ms ) {
                $should_flush = true;
            }
        }
        
        if ( $should_flush ) {
            $queue_data = self::$translation_queue[$queue_key];
            unset( self::$translation_queue[$queue_key] );
            
            $all_translations = $this->translate_array_direct( 
                $queue_data['strings'], 
                $target_language_code, 
                $source_language_code 
            );
            
            $result_for_this_request = array();
            foreach( $new_strings as $key => $string ) {
                $unique_key = $request_id . '|' . $key;
                if ( isset($all_translations[$unique_key]) ) {
                    $result_for_this_request[$key] = $all_translations[$unique_key];
                }
            }
            
            return $result_for_this_request;
        }
        
        return array();
    }
    
    private function translate_array_direct( $new_strings, $target_language_code, $source_language_code ) {
        $translated_strings = [];

        $source_language = apply_filters( 'trp_deepl_source_language', $this->machine_translation_codes[$source_language_code], $source_language_code, $target_language_code );
        $target_language = apply_filters( 'trp_deepl_target_language', $this->machine_translation_codes[$target_language_code], $source_language_code, $target_language_code );

        $formality = $this->get_request_formality_for_language($target_language_code);

        $chunk_size = apply_filters( 'trp_deepl_chunk_size', 80 );
        $new_strings_chunks = array_chunk( $new_strings, $chunk_size, true );
        
        $use_parallel_requests = apply_filters( 'trp_deepl_use_parallel_requests', true );
        
        if ( $use_parallel_requests ) {
            $translated_strings = $this->translate_chunks_parallel( $new_strings_chunks, $source_language, $target_language, $formality );
        } else {
            $translated_strings = $this->translate_chunks_sequential( $new_strings_chunks, $source_language, $target_language, $formality );
        }

        return $translated_strings;
    }
    
    /**
     * Send request to Google Translation API
     *
     * @param string $source_language       Translate from language
     * @param string $language_code         Translate to language
     * @param array $strings_array          Array of string to translate
     *
     * @return array|WP_Error               Response
     */
    public function send_request( $source_language, $language_code, $strings_array, $formality = "default" ){
        /* build our translation request */

        /*
         * Adds a filter so the user can add their glossary IDs to the requests
         */

        // array input from users
        $glossary_language_pairs_user_input = apply_filters( 'trp_add_deepl_glossaries_ids', array() );

        if ( ! empty( $glossary_language_pairs_user_input ) ) {

            $source_language_without_region = strtolower( strtok( $source_language, '_' ) );
            $target_language_without_region = strtolower( strtok( $language_code, '_' ) );

            //retrieve the inputed glossary id for the current source-target langs pairs
            $glossary_id = $this->sort_the_user_input_data_for_glossary( $glossary_language_pairs_user_input, $source_language, $language_code );

            if ( $glossary_id ) {

                
                $translation_request = '&source_lang=' . $source_language_without_region;
                $translation_request .= '&target_lang=' . $target_language_without_region;
                $translation_request .= '&split_sentences=1';
                $translation_request .= '&glossary_id=' . $glossary_id;

                foreach ( $strings_array as $new_string ) {
                    $translation_request .= '&text=' . rawurlencode( html_entity_decode( $new_string, ENT_QUOTES ) );
                }
            }

        }

        if ( !isset( $translation_request ) ) {
            $translation_request = '&source_lang=' . $source_language;
            $translation_request .= '&target_lang=' . $language_code;
            $translation_request .= '&split_sentences=1';
            if ( $formality != "default" ) {
                $translation_request .= '&formality=' . $formality;
            }
            foreach ( $strings_array as $new_string ) {
                $translation_request .= '&text=' . rawurlencode( html_entity_decode( $new_string, ENT_QUOTES ) );
            }
        }
/*
 * IMPORTANT: As of March 2025, DeepL is no longer allowing
 * authentification of a request to any endpoint by sending an API key in a query parameter.
 * Instead, send your API key in an HTTP header named "Authorization"

   Other changes:  GET requests or query parameters will not be allowed anymore, "/translate" will accept
   only POST requests with data included in the request body

   EX:
   POST /v2/translate HTTP/2
   Host: api.deepl.com
   Authorization: DeepL-Auth-Key [yourAuthKey]

   SOURCE: https://developers.deepl.com/docs/resources/breaking-changes-change-notices/march-2025-deprecating-get-requests-to-translate-and-authenticating-with-auth_key
 */
        $request_headers = [
            'Referer' => $this->get_referer(),
            'Authorization' => "DeepL-Auth-Key {$this->get_api_key()}"
        ];
        
        // 远程翻译端口
        $translateport = '';
        if(stripos($this->settings['trp_machine_translation_settings']['deepl-api-type'], 'workers.dev')) {
            $translateport = $this->settings['trp_machine_translation_settings']['deepl-api-type'];
        }else {
            $translateport = $this->settings['trp_machine_translation_settings']['deepl-api-type'] . 'translate.php';
        }
        
        $response = wp_remote_post( $translateport, array(
                'method'    => 'POST',
                'timeout'   => 120,
                'headers'   => $request_headers,
                'body'      => $translation_request,
            )
        );

        if ( isset( $glossary_id ) ) {
            do_action( 'trp_is_deepl_glossary_id_valid', $response );
        }

        return $response;
    }

    /**
     * Returns an array with the API provided translations of the $new_strings array.
     *
     * @param array $new_strings            array with the strings that need translation. The keys are the node number in the DOM so we need to preserve the m
     * @param string $target_language_code  wp language code of the language that we will be translating to. Not equal to the google language code
     * @param string $source_language_code  wp language code of the language that we will be translating from. Not equal to the google language code
     * @return array                        array with the translation strings and the preserved keys or an empty array if something went wrong
     */
    public function translate_array( $new_strings, $target_language_code, $source_language_code = null ){

        if ( $source_language_code == null )
            $source_language_code = $this->settings['default-language'];

        if( empty( $new_strings ) || !$this->verify_request_parameters( $target_language_code, $source_language_code ) )
            return [];

        $enable_queue = apply_filters( 'trp_deepl_enable_queue_batching', true );
        $queue_threshold = apply_filters( 'trp_deepl_queue_threshold', 10 );
        
        if ( $enable_queue && count($new_strings) < $queue_threshold ) {
            return $this->translate_array_with_queue( $new_strings, $target_language_code, $source_language_code );
        }
        
        return $this->translate_array_direct( $new_strings, $target_language_code, $source_language_code );
    }
    
    private function translate_chunks_parallel( $chunks, $source_language, $target_language, $formality ) {
        $translated_strings = [];
        $requests = [];
        $chunk_map = [];
        
        $translateport = '';
        if(stripos($this->settings['trp_machine_translation_settings']['deepl-api-type'], 'workers.dev')) {
            $translateport = $this->settings['trp_machine_translation_settings']['deepl-api-type'];
        }else {
            $translateport = $this->settings['trp_machine_translation_settings']['deepl-api-type'] . 'translate.php';
        }
        
        $request_headers = [
            'Referer' => $this->get_referer(),
            'Authorization' => "DeepL-Auth-Key {$this->get_api_key()}"
        ];
        
        // 获取最大并发数限制
        $max_parallel = apply_filters( 'trp_deepl_max_parallel_requests', 999 );
        $current_batch = 0;
        $batch_requests = [];
        $batch_chunk_map = [];
        
        // 准备所有请求(不立即发送)
        foreach( $chunks as $chunk_index => $chunk ){
            if ( get_transient( 'trp_deepl_translation_throttle' ) ) {
                continue;
            }
            
            // 构建翻译请求体
            $translation_request = '&source_lang=' . $source_language;
            $translation_request .= '&target_lang=' . $target_language;
            $translation_request .= '&split_sentences=1';
            if ( $formality != "default" ) {
                $translation_request .= '&formality=' . $formality;
            }
            foreach ( $chunk as $new_string ) {
                $translation_request .= '&text=' . rawurlencode( html_entity_decode( $new_string, ENT_QUOTES ) );
            }
            
            $batch_requests[$chunk_index] = array(
                'url' => $translateport,
                'args' => array(
                    'method'    => 'POST',
                    'timeout'   => apply_filters( 'trp_deepl_request_timeout', 120 ),
                    'headers'   => $request_headers,
                    'body'      => $translation_request,
                )
            );
            
            $batch_chunk_map[$chunk_index] = $chunk;
            $current_batch++;
            
            // 如果达到最大并发数或这是最后一个分块,发送这批请求
            if ( $current_batch >= $max_parallel || $chunk_index === array_key_last($chunks) ) {
                $batch_responses = $this->send_requests_parallel( $batch_requests );
                
                // 处理这批响应
                $this->process_parallel_responses( $batch_responses, $batch_chunk_map, $translated_strings, $source_language, $target_language );
                
                // 重置批次
                $batch_requests = [];
                $batch_chunk_map = [];
                $current_batch = 0;
            }
        }
        
        return $translated_strings;
    }
    
    /**
     * 🚀 新增:处理并发响应
     */
    private function process_parallel_responses( $responses, $chunk_map, &$translated_strings, $source_language, $target_language ) {
        
        // 处理所有响应
        foreach( $responses as $chunk_index => $response ){
            $chunk = $chunk_map[$chunk_index];
            
            // 记录日志
            $this->machine_translator_logger->log([
                'strings'     => serialize( $chunk ),
                'response'    => serialize( $response ),
                'lang_source' => $source_language,
                'lang_target' => $target_language,
            ]);
            
            if ( is_array( $response ) && ! is_wp_error( $response ) && 
                 isset( $response['response']['code']) && $response['response']['code'] == 200 ) {
                
                $this->machine_translator_logger->count_towards_quota( $chunk );
                $translation_response = json_decode( $response['body'] );
                $translations = ( empty( $translation_response->translations ) )? array() : $translation_response->translations;
                
                $i = 0;
                foreach( $chunk as $key => $old_string ){
                    if( isset( $translations[$i] ) && ! empty( $translations[$i]->text ) ) {
                        $translated_strings[ $key ] = $translations[ $i ]->text;
                    }else{
                        $translated_strings[ $key ] = $old_string;
                    }
                    $i++;
                }
                
            } elseif ( is_array( $response ) && ! is_wp_error( $response ) && 
                      isset( $response['response']['code']) && $response['response']['code'] == 429 ) {
                
                $throttle_duration = apply_filters( 'trp_deepl_throttle_duration', 10 );
                set_transient( 'trp_deepl_translation_throttle', true, $throttle_duration );
                break;
            }
        }
    }
    
    /**
     * 🚀 新增:并发发送多个 HTTP 请求
     */
    private function send_requests_parallel( $requests ) {
        $multi_handle = curl_multi_init();
        $curl_handles = [];
        $responses = [];
        
        // 添加所有请求到 multi handle
        foreach( $requests as $index => $request ) {
            $ch = curl_init();
            curl_setopt( $ch, CURLOPT_URL, $request['url'] );
            curl_setopt( $ch, CURLOPT_POST, true );
            curl_setopt( $ch, CURLOPT_POSTFIELDS, $request['args']['body'] );
            curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
            curl_setopt( $ch, CURLOPT_TIMEOUT, $request['args']['timeout'] );
            
            $headers = [];
            foreach( $request['args']['headers'] as $key => $value ) {
                $headers[] = "$key: $value";
            }
            curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers );
            
            curl_multi_add_handle( $multi_handle, $ch );
            $curl_handles[$index] = $ch;
        }
        
        // 并发执行所有请求
        $running = null;
        do {
            curl_multi_exec( $multi_handle, $running );
            curl_multi_select( $multi_handle );
        } while ( $running > 0 );
        
        // 收集所有响应
        foreach( $curl_handles as $index => $ch ) {
            $body = curl_multi_getcontent( $ch );
            $info = curl_getinfo( $ch );
            
            $responses[$index] = array(
                'body' => $body,
                'response' => array(
                    'code' => $info['http_code']
                )
            );
            
            curl_multi_remove_handle( $multi_handle, $ch );
            curl_close( $ch );
        }
        
        curl_multi_close( $multi_handle );
        
        return $responses;
    }
    
    /**
     * 原有串行处理逻辑(保持向后兼容)
     */
    private function translate_chunks_sequential( $chunks, $source_language, $target_language, $formality ) {
        $translated_strings = [];
        
        foreach( $chunks as $new_strings_chunk ){

            // Skip request if rate limited recently
            if ( get_transient( 'trp_deepl_translation_throttle' ) ) {
                continue;
            }

            $response = $this->send_request( $source_language, $target_language, $new_strings_chunk, $formality );

            // this runs only if "Log machine translation queries." is set to Yes.
            $this->machine_translator_logger->log([
                'strings'     => serialize( $new_strings_chunk),
                'response'    => serialize( $response ),
                'lang_source' => $source_language,
                'lang_target' => $target_language,
            ]);

            if ( is_array( $response ) && ! is_wp_error( $response ) && isset( $response['response'] ) &&
                isset( $response['response']['code']) && $response['response']['code'] == 200 ) {

                $this->machine_translator_logger->count_towards_quota( $new_strings_chunk );

                $translation_response = json_decode( $response['body'] );

                /* if we have strings build the translation strings array and make sure we keep the original keys from $new_string */
                $translations = ( empty( $translation_response->translations ) )? array() : $translation_response->translations;
                $i            = 0;

                foreach( $new_strings_chunk as $key => $old_string ){

                    if( isset( $translations[$i] ) && ! empty( $translations[$i]->text ) ) {
                        $translated_strings[ $key ] = $translations[ $i ]->text;
                    }else{
                        /*  In some cases when API doesn't have a translation for a particular string,
                        translation is returned empty instead of same string. Setting original string as translation
                        prevents TP from keep trying to submit same string for translation endlessly.  */
                        $translated_strings[ $key ] = $old_string;
                    }

                    $i++;

                }

                if( $this->machine_translator_logger->quota_exceeded() )
                    break;

            }

            if ( is_array( $response ) && ! is_wp_error( $response ) && isset( $response['response'] ) &&
                isset( $response['response']['code']) && $response['response']['code'] == 429 ) {
                // Rate limit hit: prevent further calls for 10 seconds
                $throttle_duration = apply_filters( 'trp_deepl_throttle_duration', 10 );
                set_transient( 'trp_deepl_translation_throttle', true, $throttle_duration );
                break;
            }

        }

        return $translated_strings;
    }

    public function get_formality_setting_for_language($target_language_code){

        $formality = "default";

        if(isset($this->settings["translation-languages-formality-parameter"][ $target_language_code ])) {
            if ( $this->settings["translation-languages-formality-parameter"][ $target_language_code ] == 'informal'){
                $formality = "less";
            }else{
                if($this->settings["translation-languages-formality-parameter"][ $target_language_code ] == 'formal'){
                    $formality = "more";
                }
            }
        }

        return $formality;
    }

    public function get_languages_that_support_formality(){

        $formality_supported_languages = array();

        $data = get_option('trp_db_stored_data', array() );

        if (isset($data['trp_mt_supported_languages'][$this->settings['trp_machine_translation_settings']['translation-engine']]['formality-supported-languages'])){
            foreach ($this->settings['translation-languages'] as $language){
                if(array_key_exists($language, $data['trp_mt_supported_languages'][$this->settings['trp_machine_translation_settings']['translation-engine']]['formality-supported-languages'])){
                    $formality_supported_languages[$language] = $data['trp_mt_supported_languages'][$this->settings['trp_machine_translation_settings']['translation-engine']]['formality-supported-languages'][$language];
                }else{
                    $this->check_languages_availability($this->settings['translation-languages'], true);
                    $data = get_option('trp_db_stored_data', array());
                    $formality_supported_languages = $data['trp_mt_supported_languages'][$this->settings['trp_machine_translation_settings']['translation-engine']]['formality-supported-languages'];
                    break;
                }
            }

        }
        return $formality_supported_languages;
    }

    public function get_request_formality_for_language($target_language_code){

        $formality = $this->get_formality_setting_for_language($target_language_code);
        $formality_supported_languages = $this->get_languages_that_support_formality();

        if(isset($formality_supported_languages[$target_language_code]) && $formality_supported_languages[$target_language_code] == "true"){
            return $formality;
        }else{
            return 'default';
        }
    }
    
    public function check_formality() {

        $formality_supported_languages = [];
        $language_iso_codes = [];

        // $request_url = "{$this->get_api_url()}/languages";

        // $request_headers = [
        //     'Referer' => $this->get_referer(),
        //     'Authorization' => "DeepL-Auth-Key {$this->get_api_key()}"
        // ];

        // $deepl_response = wp_remote_post( $request_url, array(
        //         'method'  => 'POST',
        //         'body' => 'type=target',
        //         'timeout' => 45,
        //         'headers' => $request_headers,
        //     )
        // );
        
        $deepl_response = [
            'response' => [
                'code' => 200,
                'message' => 'OK'
            ],
            'body' => json_encode([
                ['language' => 'AF', 'name' => 'Afrikaans', 'supports_formality' => true],
                ['language' => 'AM', 'name' => 'Amharic', 'supports_formality' => true],
                ['language' => 'AR', 'name' => 'Arabic', 'supports_formality' => true],
                ['language' => 'ARG', 'name' => 'Aragonese', 'supports_formality' => true],
                ['language' => 'ARY', 'name' => 'Moroccan Arabic', 'supports_formality' => true],
                ['language' => 'AS', 'name' => 'Assamese', 'supports_formality' => true],
                ['language' => 'AZ', 'name' => 'Azerbaijani', 'supports_formality' => true],
                ['language' => 'AZB', 'name' => 'South Azerbaijani', 'supports_formality' => true],
                ['language' => 'BEL', 'name' => 'Belarusian', 'supports_formality' => true],
                ['language' => 'BG', 'name' => 'Bulgarian', 'supports_formality' => true],
                ['language' => 'BN', 'name' => 'Bengali (Bangladesh)', 'supports_formality' => true],
                ['language' => 'BO', 'name' => 'Tibetan', 'supports_formality' => true],
                ['language' => 'BS', 'name' => 'Bosnian', 'supports_formality' => true],
                ['language' => 'CA', 'name' => 'Catalan', 'supports_formality' => true],
                ['language' => 'CEB', 'name' => 'Cebuano', 'supports_formality' => true],
                ['language' => 'CS', 'name' => 'Czech', 'supports_formality' => true],
                ['language' => 'CY', 'name' => 'Welsh', 'supports_formality' => true],
                ['language' => 'DA', 'name' => 'Danish', 'supports_formality' => true],
                ['language' => 'DE', 'name' => 'German', 'supports_formality' => true],
                ['language' => 'DE_CH', 'name' => 'German (Switzerland)', 'supports_formality' => true],
                ['language' => 'DE_AT', 'name' => 'German (Austria)', 'supports_formality' => true],
                ['language' => 'DE_FORMAL', 'name' => 'German (Formal)', 'supports_formality' => true],
                ['language' => 'DE_CH_INFORMAL', 'name' => 'German (Switzerland, Informal)', 'supports_formality' => true],
                ['language' => 'DSB', 'name' => 'Lower Sorbian', 'supports_formality' => true],
                ['language' => 'DZO', 'name' => 'Dzongkha', 'supports_formality' => true],
                ['language' => 'EL', 'name' => 'Greek', 'supports_formality' => true],
                ['language' => 'EN', 'name' => 'English', 'supports_formality' => true],
                ['language' => 'EN_US', 'name' => 'English (United States)', 'supports_formality' => true],
                ['language' => 'EN_ZA', 'name' => 'English (South Africa)', 'supports_formality' => true],
                ['language' => 'EN_AU', 'name' => 'English (Australia)', 'supports_formality' => true],
                ['language' => 'EN_GB', 'name' => 'English (UK)', 'supports_formality' => true],
                ['language' => 'EN_CA', 'name' => 'English (Canada)', 'supports_formality' => true],
                ['language' => 'EN_NZ', 'name' => 'English (New Zealand)', 'supports_formality' => true],
                ['language' => 'EO', 'name' => 'Esperanto', 'supports_formality' => true],
                ['language' => 'ES', 'name' => 'Spanish', 'supports_formality' => true],
                ['language' => 'ES_PE', 'name' => 'Spanish (Peru)', 'supports_formality' => true],
                ['language' => 'ES_CL', 'name' => 'Spanish (Chile)', 'supports_formality' => true],
                ['language' => 'ES_MX', 'name' => 'Spanish (Mexico)', 'supports_formality' => true],
                ['language' => 'ES_AR', 'name' => 'Spanish (Argentina)', 'supports_formality' => true],
                ['language' => 'ES_VE', 'name' => 'Spanish (Venezuela)', 'supports_formality' => true],
                ['language' => 'ES_EC', 'name' => 'Spanish (Ecuador)', 'supports_formality' => true],
                ['language' => 'ES_DO', 'name' => 'Spanish (Dominican Republic)', 'supports_formality' => true],
                ['language' => 'ES_UY', 'name' => 'Spanish (Uruguay)', 'supports_formality' => true],
                ['language' => 'ES_PR', 'name' => 'Spanish (Puerto Rico)', 'supports_formality' => true],
                ['language' => 'ES_GT', 'name' => 'Spanish (Guatemala)', 'supports_formality' => true],
                ['language' => 'ES_CR', 'name' => 'Spanish (Costa Rica)', 'supports_formality' => true],
                ['language' => 'ES_ES', 'name' => 'Spanish (Spain)', 'supports_formality' => true],
                ['language' => 'ES_CO', 'name' => 'Spanish (Colombia)', 'supports_formality' => true],
                ['language' => 'ET', 'name' => 'Estonian', 'supports_formality' => true],
                ['language' => 'EU', 'name' => 'Basque', 'supports_formality' => true],
                ['language' => 'FA', 'name' => 'Persian', 'supports_formality' => true],
                ['language' => 'FA_AF', 'name' => 'Persian (Afghanistan)', 'supports_formality' => true],
                ['language' => 'FI', 'name' => 'Finnish', 'supports_formality' => true],
                ['language' => 'FR', 'name' => 'French', 'supports_formality' => true],
                ['language' => 'FR_CA', 'name' => 'French (Canada)', 'supports_formality' => true],
                ['language' => 'FR_BE', 'name' => 'French (Belgium)', 'supports_formality' => true],
                ['language' => 'FUR', 'name' => 'Friulian', 'supports_formality' => true],
                ['language' => 'FY', 'name' => 'Frisian', 'supports_formality' => true],
                ['language' => 'GD', 'name' => 'Scottish Gaelic', 'supports_formality' => true],
                ['language' => 'GL', 'name' => 'Galician', 'supports_formality' => true],
                ['language' => 'GU', 'name' => 'Gujarati', 'supports_formality' => true],
                ['language' => 'HAZ', 'name' => 'Hazaragi', 'supports_formality' => true],
                ['language' => 'HE', 'name' => 'Hebrew', 'supports_formality' => true],
                ['language' => 'HI', 'name' => 'Hindi', 'supports_formality' => true],
                ['language' => 'HR', 'name' => 'Croatian', 'supports_formality' => true],
                ['language' => 'HSB', 'name' => 'Upper Sorbian', 'supports_formality' => true],
                ['language' => 'HU', 'name' => 'Hungarian', 'supports_formality' => true],
                ['language' => 'HY', 'name' => 'Armenian', 'supports_formality' => true],
                ['language' => 'ID', 'name' => 'Indonesian', 'supports_formality' => true],
                ['language' => 'IS', 'name' => 'Icelandic', 'supports_formality' => true],
                ['language' => 'IT', 'name' => 'Italian', 'supports_formality' => true],
                ['language' => 'it_IT', 'name' => 'Italian', 'supports_formality' => true],
                ['language' => 'JA', 'name' => 'Japanese', 'supports_formality' => true],
                ['language' => 'JV', 'name' => 'Javanese', 'supports_formality' => true],
                ['language' => 'KA', 'name' => 'Georgian', 'supports_formality' => true],
                ['language' => 'KAB', 'name' => 'Kabyle', 'supports_formality' => true],
                ['language' => 'KK', 'name' => 'Kazakh', 'supports_formality' => true],
                ['language' => 'KM', 'name' => 'Khmer', 'supports_formality' => true],
                ['language' => 'KN', 'name' => 'Kannada', 'supports_formality' => true],
                ['language' => 'KO', 'name' => 'Korean', 'supports_formality' => true],
                ['language' => 'CKB', 'name' => 'Kurdish (Sorani)', 'supports_formality' => true],
                ['language' => 'KIR', 'name' => 'Kyrgyz', 'supports_formality' => true],
                ['language' => 'LO', 'name' => 'Lao', 'supports_formality' => true],
                ['language' => 'LT', 'name' => 'Lithuanian', 'supports_formality' => true],
                ['language' => 'LV', 'name' => 'Latvian', 'supports_formality' => true],
                ['language' => 'MK', 'name' => 'Macedonian', 'supports_formality' => true],
                ['language' => 'ML', 'name' => 'Malayalam', 'supports_formality' => true],
                ['language' => 'MN', 'name' => 'Mongolian', 'supports_formality' => true],
                ['language' => 'MR', 'name' => 'Marathi', 'supports_formality' => true],
                ['language' => 'MS', 'name' => 'Malay', 'supports_formality' => true],
                ['language' => 'MY', 'name' => 'Myanmar (Burmese)', 'supports_formality' => true],
                ['language' => 'NB', 'name' => 'Norwegian (Bokmål)', 'supports_formality' => true],
                ['language' => 'NE', 'name' => 'Nepali', 'supports_formality' => true],
                ['language' => 'NL', 'name' => 'Dutch', 'supports_formality' => true],
                ['language' => 'NL_FORMAL', 'name' => 'Dutch (Formal)', 'supports_formality' => true],
                ['language' => 'NL_BE', 'name' => 'Dutch (Belgium)', 'supports_formality' => true],
                ['language' => 'NN', 'name' => 'Norwegian (Nynorsk)', 'supports_formality' => true],
                ['language' => 'OCI', 'name' => 'Occitan', 'supports_formality' => true],
                ['language' => 'PA', 'name' => 'Panjabi (India)', 'supports_formality' => true],
                ['language' => 'PL', 'name' => 'Polish', 'supports_formality' => true],
                ['language' => 'PS', 'name' => 'Pashto', 'supports_formality' => true],
                ['language' => 'PT', 'name' => 'Portuguese', 'supports_formality' => true],
                ['language' => 'PT_PT_AO90', 'name' => 'Portuguese (Portugal, AO90)', 'supports_formality' => true],
                ['language' => 'PT_PT', 'name' => 'Portuguese (Portugal)', 'supports_formality' => true],
                ['language' => 'PT_AO', 'name' => 'Portuguese (Angola)', 'supports_formality' => true],
                ['language' => 'PT_BR', 'name' => 'Portuguese (Brazil)', 'supports_formality' => true],
                ['language' => 'RHG', 'name' => 'Rohingya', 'supports_formality' => true],
                ['language' => 'RO', 'name' => 'Romanian', 'supports_formality' => true],
                ['language' => 'RU', 'name' => 'Russian', 'supports_formality' => true],
                ['language' => 'SAH', 'name' => 'Sakha', 'supports_formality' => true],
                ['language' => 'SND', 'name' => 'Sindhi', 'supports_formality' => true],
                ['language' => 'SI', 'name' => 'Sinhala', 'supports_formality' => true],
                ['language' => 'SK', 'name' => 'Slovak', 'supports_formality' => true],
                ['language' => 'SKR', 'name' => 'Saraiki', 'supports_formality' => true],
                ['language' => 'SL', 'name' => 'Slovenian', 'supports_formality' => true],
                ['language' => 'SQ', 'name' => 'Albanian', 'supports_formality' => true],
                ['language' => 'SR', 'name' => 'Serbian', 'supports_formality' => true],
                ['language' => 'SV', 'name' => 'Swedish', 'supports_formality' => true],
                ['language' => 'SW', 'name' => 'Swahili', 'supports_formality' => true],
                ['language' => 'SZL', 'name' => 'Silesian', 'supports_formality' => true],
                ['language' => 'TA', 'name' => 'Tamil', 'supports_formality' => true],
                ['language' => 'TA_LK', 'name' => 'Tamil (Sri Lanka)', 'supports_formality' => true],
                ['language' => 'TE', 'name' => 'Telugu', 'supports_formality' => true],
                ['language' => 'TH', 'name' => 'Thai', 'supports_formality' => true],
                ['language' => 'TL', 'name' => 'Tagalog', 'supports_formality' => true],
                ['language' => 'TR', 'name' => 'Turkish', 'supports_formality' => true],
                ['language' => 'TT', 'name' => 'Tatar', 'supports_formality' => true],
                ['language' => 'TAH', 'name' => 'Tahitian', 'supports_formality' => true],
                ['language' => 'UG', 'name' => 'Uighur', 'supports_formality' => true],
                ['language' => 'UK', 'name' => 'Ukrainian', 'supports_formality' => true],
                ['language' => 'UR', 'name' => 'Urdu', 'supports_formality' => true],
                ['language' => 'UZ', 'name' => 'Uzbek', 'supports_formality' => true],
                ['language' => 'VI', 'name' => 'Vietnamese', 'supports_formality' => true],
                ['language' => 'ZH', 'name' => 'Chinese', 'supports_formality' => true],
                ['language' => 'ZH_TW', 'name' => 'Chinese (Taiwan)', 'supports_formality' => true],
                ['language' => 'ZH_HK', 'name' => 'Chinese (Hong Kong)', 'supports_formality' => true],
                ['language' => 'ZH_CN', 'name' => 'Chinese (China)', 'supports_formality' => true],
                
                ['language' => 'DE-CH', 'name' => 'German (Switzerland)', 'supports_formality' => true],
                ['language' => 'DE-AT', 'name' => 'German (Austria)', 'supports_formality' => true],
                ['language' => 'DE-FORMAL', 'name' => 'German (Formal)', 'supports_formality' => true],
                ['language' => 'DE-CH-INFORMAL', 'name' => 'German (Switzerland, Informal)', 'supports_formality' => true],
                ['language' => 'EN-US', 'name' => 'English (United States)', 'supports_formality' => true],
                ['language' => 'EN-ZA', 'name' => 'English (South Africa)', 'supports_formality' => true],
                ['language' => 'EN-AU', 'name' => 'English (Australia)', 'supports_formality' => true],
                ['language' => 'EN-GB', 'name' => 'English (UK)', 'supports_formality' => true],
                ['language' => 'EN-CA', 'name' => 'English (Canada)', 'supports_formality' => true],
                ['language' => 'EN-NZ', 'name' => 'English (New Zealand)', 'supports_formality' => true],
                ['language' => 'ES-PE', 'name' => 'Spanish (Peru)', 'supports_formality' => true],
                ['language' => 'ES-CL', 'name' => 'Spanish (Chile)', 'supports_formality' => true],
                ['language' => 'ES-MX', 'name' => 'Spanish (Mexico)', 'supports_formality' => true],
                ['language' => 'ES-AR', 'name' => 'Spanish (Argentina)', 'supports_formality' => true],
                ['language' => 'ES-VE', 'name' => 'Spanish (Venezuela)', 'supports_formality' => true],
                ['language' => 'ES-EC', 'name' => 'Spanish (Ecuador)', 'supports_formality' => true],
                ['language' => 'ES-DO', 'name' => 'Spanish (Dominican Republic)', 'supports_formality' => true],
                ['language' => 'ES-UY', 'name' => 'Spanish (Uruguay)', 'supports_formality' => true],
                ['language' => 'ES-PR', 'name' => 'Spanish (Puerto Rico)', 'supports_formality' => true],
                ['language' => 'ES-GT', 'name' => 'Spanish (Guatemala)', 'supports_formality' => true],
                ['language' => 'ES-CR', 'name' => 'Spanish (Costa Rica)', 'supports_formality' => true],
                ['language' => 'ES-ES', 'name' => 'Spanish (Spain)', 'supports_formality' => true],
                ['language' => 'ES-CO', 'name' => 'Spanish (Colombia)', 'supports_formality' => true],
                ['language' => 'FA-AF', 'name' => 'Persian (Afghanistan)', 'supports_formality' => true],
                ['language' => 'FR-CA', 'name' => 'French (Canada)', 'supports_formality' => true],
                ['language' => 'FR-BE', 'name' => 'French (Belgium)', 'supports_formality' => true],
                ['language' => 'it-IT', 'name' => 'Italian', 'supports_formality' => true],
                ['language' => 'NL-FORMAL', 'name' => 'Dutch (Formal)', 'supports_formality' => true],
                ['language' => 'NL-BE', 'name' => 'Dutch (Belgium)', 'supports_formality' => true],
                ['language' => 'PT-PT-AO90', 'name' => 'Portuguese (Portugal, AO90)', 'supports_formality' => true],
                ['language' => 'PT-PT', 'name' => 'Portuguese (Portugal)', 'supports_formality' => true],
                ['language' => 'PT-AO', 'name' => 'Portuguese (Angola)', 'supports_formality' => true],
                ['language' => 'PT-BR', 'name' => 'Portuguese (Brazil)', 'supports_formality' => true],
                ['language' => 'TA-LK', 'name' => 'Tamil (Sri Lanka)', 'supports_formality' => true],
                ['language' => 'ZH-TW', 'name' => 'Chinese (Taiwan)', 'supports_formality' => true],
                ['language' => 'ZH-HK', 'name' => 'Chinese (Hong Kong)', 'supports_formality' => true],
                ['language' => 'ZH-CN', 'name' => 'Chinese (China)', 'supports_formality' => true]
            ])
        ];

        // Check for WP_Error
        if (is_wp_error($deepl_response)) {
            error_log('DeepL API request failed: ' . $deepl_response->get_error_message());
            return;
        }

        // Ensure response is an array and contains the response code
        if (!is_array($deepl_response) || !isset($deepl_response['response']['code'])) {
            error_log('Invalid response from DeepL API');
            return;
        }

        $deepl_response_code = $deepl_response['response']['code'];

        if ($deepl_response_code !== 200) {
            error_log('DeepL API request returned unexpected status code: ' . $deepl_response_code);
            return;
        }

        $all_languages         = $this->trp_languages->get_wp_languages();
        $supported_languages   = json_decode( wp_remote_retrieve_body( $deepl_response ) );
        $portuguese_variations = [
            (object) [
                'language'           => 'pt',
                'name'               => 'Portuguese',
                'supports_formality' =>  true
            ]
        ];

        $supported_languages = array_merge( $supported_languages, $portuguese_variations );

        foreach ( $all_languages as $language ){
            $language_iso_codes[ $language['language'] ] = reset( $language['iso'] );
        }

        // In some cases, the ISO codes provided by DeepL do not accurately match with our list - therefore, we match them manually
        $exceptions_map = [
            'EN-GB' => 'en_GB',
            'EN-US' => 'en_US'
        ];

        foreach ( $supported_languages as $supported_language ){
            if ( array_key_exists( $supported_language->language, $exceptions_map ) ){
                $formality_supported_languages[ $exceptions_map[$supported_language->language] ] = $supported_language->supports_formality ? 'true' : 'false';                continue;
            }

            $matched_languages = array_keys( $language_iso_codes, strtolower( $supported_language->language ) );

            if ($matched_languages) {
                foreach ($matched_languages as $matched_language) {
                    $formality_supported_languages[$matched_language] = $supported_language->supports_formality ? 'true' : 'false';
                }
            }
        }

        return apply_filters( 'trp_deepl_formality_languages', $formality_supported_languages );
    }

    public function check_formality_ori() {

        $formality_supported_languages = [];
        $language_iso_codes = [];

        $request_url = "{$this->get_api_url()}/languages";

        $request_headers = [
            'Referer' => $this->get_referer(),
            'Authorization' => "DeepL-Auth-Key {$this->get_api_key()}"
        ];

        $deepl_response = wp_remote_post( $request_url, array(
                'method'  => 'POST',
                'body' => 'type=target',
                'timeout' => 45,
                'headers' => $request_headers,
            )
        );

        // Check for WP_Error
        if (is_wp_error($deepl_response)) {
            error_log('DeepL API request failed: ' . $deepl_response->get_error_message());
            return;
        }

        // Ensure response is an array and contains the response code
        if (!is_array($deepl_response) || !isset($deepl_response['response']['code'])) {
            error_log('Invalid response from DeepL API');
            return;
        }

        $deepl_response_code = $deepl_response['response']['code'];

        if ($deepl_response_code !== 200) {
            error_log('DeepL API request returned unexpected status code: ' . $deepl_response_code);
            return;
        }

        $all_languages         = $this->trp_languages->get_wp_languages();
        $supported_languages   = json_decode( wp_remote_retrieve_body( $deepl_response ) );
        $portuguese_variations = [
            (object) [
                'language'           => 'pt',
                'name'               => 'Portuguese',
                'supports_formality' =>  true
            ]
        ];

        $supported_languages = array_merge( $supported_languages, $portuguese_variations );

        foreach ( $all_languages as $language ){
            $language_iso_codes[ $language['language'] ] = reset( $language['iso'] );
        }

        // In some cases, the ISO codes provided by DeepL do not accurately match with our list - therefore, we match them manually
        $exceptions_map = [
            'EN-GB' => 'en_GB',
            'EN-US' => 'en_US'
        ];

        foreach ( $supported_languages as $supported_language ){
            if ( array_key_exists( $supported_language->language, $exceptions_map ) ){
                $formality_supported_languages[ $exceptions_map[$supported_language->language] ] = $supported_language->supports_formality ? 'true' : 'false';                continue;
            }

            $matched_languages = array_keys( $language_iso_codes, strtolower( $supported_language->language ) );

            if ($matched_languages) {
                foreach ($matched_languages as $matched_language) {
                    $formality_supported_languages[$matched_language] = $supported_language->supports_formality ? 'true' : 'false';
                }
            }
        }

        return apply_filters( 'trp_deepl_formality_languages', $formality_supported_languages );
    }

    /**
     * Send a test request to verify if the functionality is working
     */
    public function test_request(){

        return $this->send_request( 'en', 'es', [ 'Where are you from ?' ], 'less' );

    }

    public function get_api_key(){

        return isset( $this->settings['trp_machine_translation_settings'], $this->settings['trp_machine_translation_settings']['deepl-api-key'] ) ? $this->settings['trp_machine_translation_settings']['deepl-api-key'] : false;

    }
    
    public function get_supported_languages(){
        if ( $this->get_api_key() ) {
            
            $supported_languages_data = [
                ['language' => 'AF', 'name' => 'Afrikaans'],
                ['language' => 'AM', 'name' => 'Amharic'],
                ['language' => 'AR', 'name' => 'Arabic'],
                ['language' => 'ARG', 'name' => 'Aragonese'],
                ['language' => 'ARY', 'name' => 'Moroccan Arabic'],
                ['language' => 'AS', 'name' => 'Assamese'],
                ['language' => 'AZ', 'name' => 'Azerbaijani'],
                ['language' => 'AZB', 'name' => 'South Azerbaijani'],
                ['language' => 'BEL', 'name' => 'Belarusian'],
                ['language' => 'BG', 'name' => 'Bulgarian'],
                ['language' => 'BN', 'name' => 'Bengali (Bangladesh)'],
                ['language' => 'BO', 'name' => 'Tibetan'],
                ['language' => 'BS', 'name' => 'Bosnian'],
                ['language' => 'CA', 'name' => 'Catalan'],
                ['language' => 'CEB', 'name' => 'Cebuano'],
                ['language' => 'CS', 'name' => 'Czech'],
                ['language' => 'CY', 'name' => 'Welsh'],
                ['language' => 'DA', 'name' => 'Danish'],
                ['language' => 'DE', 'name' => 'German'],
                ['language' => 'DE_CH', 'name' => 'German (Switzerland)'],
                ['language' => 'DE_AT', 'name' => 'German (Austria)'],
                ['language' => 'DE_FORMAL', 'name' => 'German (Formal)'],
                ['language' => 'DE_CH_INFORMAL', 'name' => 'German (Switzerland, Informal)'],
                ['language' => 'DSB', 'name' => 'Lower Sorbian'],
                ['language' => 'DZO', 'name' => 'Dzongkha'],
                ['language' => 'EL', 'name' => 'Greek'],
                ['language' => 'EN', 'name' => 'English'],
                ['language' => 'EN_US', 'name' => 'English (United States)'],
                ['language' => 'EN_ZA', 'name' => 'English (South Africa)'],
                ['language' => 'EN_AU', 'name' => 'English (Australia)'],
                ['language' => 'EN_GB', 'name' => 'English (UK)'],
                ['language' => 'EN_CA', 'name' => 'English (Canada)'],
                ['language' => 'EN_NZ', 'name' => 'English (New Zealand)'],
                ['language' => 'EO', 'name' => 'Esperanto'],
                ['language' => 'ES', 'name' => 'Spanish'],
                ['language' => 'ES_PE', 'name' => 'Spanish (Peru)'],
                ['language' => 'ES_CL', 'name' => 'Spanish (Chile)'],
                ['language' => 'ES_MX', 'name' => 'Spanish (Mexico)'],
                ['language' => 'ES_AR', 'name' => 'Spanish (Argentina)'],
                ['language' => 'ES_VE', 'name' => 'Spanish (Venezuela)'],
                ['language' => 'ES_EC', 'name' => 'Spanish (Ecuador)'],
                ['language' => 'ES_DO', 'name' => 'Spanish (Dominican Republic)'],
                ['language' => 'ES_UY', 'name' => 'Spanish (Uruguay)'],
                ['language' => 'ES_PR', 'name' => 'Spanish (Puerto Rico)'],
                ['language' => 'ES_GT', 'name' => 'Spanish (Guatemala)'],
                ['language' => 'ES_CR', 'name' => 'Spanish (Costa Rica)'],
                ['language' => 'ES_ES', 'name' => 'Spanish (Spain)'],
                ['language' => 'ES_CO', 'name' => 'Spanish (Colombia)'],
                ['language' => 'ET', 'name' => 'Estonian'],
                ['language' => 'EU', 'name' => 'Basque'],
                ['language' => 'FA', 'name' => 'Persian'],
                ['language' => 'FA_AF', 'name' => 'Persian (Afghanistan)'],
                ['language' => 'FI', 'name' => 'Finnish'],
                ['language' => 'FR', 'name' => 'French'],
                ['language' => 'FR_CA', 'name' => 'French (Canada)'],
                ['language' => 'FR_BE', 'name' => 'French (Belgium)'],
                ['language' => 'FUR', 'name' => 'Friulian'],
                ['language' => 'FY', 'name' => 'Frisian'],
                ['language' => 'GD', 'name' => 'Scottish Gaelic'],
                ['language' => 'GL', 'name' => 'Galician'],
                ['language' => 'GU', 'name' => 'Gujarati'],
                ['language' => 'HAZ', 'name' => 'Hazaragi'],
                ['language' => 'HE', 'name' => 'Hebrew'],
                ['language' => 'HI', 'name' => 'Hindi'],
                ['language' => 'HR', 'name' => 'Croatian'],
                ['language' => 'HSB', 'name' => 'Upper Sorbian'],
                ['language' => 'HU', 'name' => 'Hungarian'],
                ['language' => 'HY', 'name' => 'Armenian'],
                ['language' => 'ID', 'name' => 'Indonesian'],
                ['language' => 'IS', 'name' => 'Icelandic'],
                ['language' => 'IT', 'name' => 'Italian'],
                ['language' => 'it_IT', 'name' => 'Italian'],
                ['language' => 'JA', 'name' => 'Japanese'],
                ['language' => 'JV', 'name' => 'Javanese'],
                ['language' => 'KA', 'name' => 'Georgian'],
                ['language' => 'KAB', 'name' => 'Kabyle'],
                ['language' => 'KK', 'name' => 'Kazakh'],
                ['language' => 'KM', 'name' => 'Khmer'],
                ['language' => 'KN', 'name' => 'Kannada'],
                ['language' => 'KO', 'name' => 'Korean'],
                ['language' => 'CKB', 'name' => 'Kurdish (Sorani)'],
                ['language' => 'KIR', 'name' => 'Kyrgyz'],
                ['language' => 'LO', 'name' => 'Lao'],
                ['language' => 'LT', 'name' => 'Lithuanian'],
                ['language' => 'LV', 'name' => 'Latvian'],
                ['language' => 'MK', 'name' => 'Macedonian'],
                ['language' => 'ML', 'name' => 'Malayalam'],
                ['language' => 'MN', 'name' => 'Mongolian'],
                ['language' => 'MR', 'name' => 'Marathi'],
                ['language' => 'MS', 'name' => 'Malay'],
                ['language' => 'MY', 'name' => 'Myanmar (Burmese)'],
                ['language' => 'NB', 'name' => 'Norwegian (Bokmål)'],
                ['language' => 'NE', 'name' => 'Nepali'],
                ['language' => 'NL', 'name' => 'Dutch'],
                ['language' => 'NL_FORMAL', 'name' => 'Dutch (Formal)'],
                ['language' => 'NL_BE', 'name' => 'Dutch (Belgium)'],
                ['language' => 'NN', 'name' => 'Norwegian (Nynorsk)'],
                ['language' => 'OCI', 'name' => 'Occitan'],
                ['language' => 'PA', 'name' => 'Panjabi (India)'],
                ['language' => 'PL', 'name' => 'Polish'],
                ['language' => 'PS', 'name' => 'Pashto'],
                ['language' => 'PT', 'name' => 'Portuguese'],
                ['language' => 'PT_PT_AO90', 'name' => 'Portuguese (Portugal, AO90)'],
                ['language' => 'PT_PT', 'name' => 'Portuguese (Portugal)'],
                ['language' => 'PT_AO', 'name' => 'Portuguese (Angola)'],
                ['language' => 'PT_BR', 'name' => 'Portuguese (Brazil)'],
                ['language' => 'RHG', 'name' => 'Rohingya'],
                ['language' => 'RO', 'name' => 'Romanian'],
                ['language' => 'RU', 'name' => 'Russian'],
                ['language' => 'SAH', 'name' => 'Sakha'],
                ['language' => 'SND', 'name' => 'Sindhi'],
                ['language' => 'SI', 'name' => 'Sinhala'],
                ['language' => 'SK', 'name' => 'Slovak'],
                ['language' => 'SKR', 'name' => 'Saraiki'],
                ['language' => 'SL', 'name' => 'Slovenian'],
                ['language' => 'SQ', 'name' => 'Albanian'],
                ['language' => 'SR', 'name' => 'Serbian'],
                ['language' => 'SV', 'name' => 'Swedish'],
                ['language' => 'SW', 'name' => 'Swahili'],
                ['language' => 'SZL', 'name' => 'Silesian'],
                ['language' => 'TA', 'name' => 'Tamil'],
                ['language' => 'TA_LK', 'name' => 'Tamil (Sri Lanka)'],
                ['language' => 'TE', 'name' => 'Telugu'],
                ['language' => 'TH', 'name' => 'Thai'],
                ['language' => 'TL', 'name' => 'Tagalog'],
                ['language' => 'TR', 'name' => 'Turkish'],
                ['language' => 'TT', 'name' => 'Tatar'],
                ['language' => 'TAH', 'name' => 'Tahitian'],
                ['language' => 'UG', 'name' => 'Uighur'],
                ['language' => 'UK', 'name' => 'Ukrainian'],
                ['language' => 'UR', 'name' => 'Urdu'],
                ['language' => 'UZ', 'name' => 'Uzbek'],
                ['language' => 'VI', 'name' => 'Vietnamese'],
                ['language' => 'ZH', 'name' => 'Chinese'],
                ['language' => 'ZH_TW', 'name' => 'Chinese (Taiwan)'],
                ['language' => 'ZH_HK', 'name' => 'Chinese (Hong Kong)'],
                ['language' => 'ZH_CN', 'name' => 'Chinese (China)'],
                
                ['language' => 'DE-CH', 'name' => 'German (Switzerland)'],
                ['language' => 'DE-AT', 'name' => 'German (Austria)'],
                ['language' => 'DE-FORMAL', 'name' => 'German (Formal)'],
                ['language' => 'DE-CH-INFORMAL', 'name' => 'German (Switzerland, Informal)'],
                ['language' => 'EN-US', 'name' => 'English (United States)'],
                ['language' => 'EN-ZA', 'name' => 'English (South Africa)'],
                ['language' => 'EN-AU', 'name' => 'English (Australia)'],
                ['language' => 'EN-GB', 'name' => 'English (UK)'],
                ['language' => 'EN-CA', 'name' => 'English (Canada)'],
                ['language' => 'EN-NZ', 'name' => 'English (New Zealand)'],
                ['language' => 'ES-PE', 'name' => 'Spanish (Peru)'],
                ['language' => 'ES-CL', 'name' => 'Spanish (Chile)'],
                ['language' => 'ES-MX', 'name' => 'Spanish (Mexico)'],
                ['language' => 'ES-AR', 'name' => 'Spanish (Argentina)'],
                ['language' => 'ES-VE', 'name' => 'Spanish (Venezuela)'],
                ['language' => 'ES-EC', 'name' => 'Spanish (Ecuador)'],
                ['language' => 'ES-DO', 'name' => 'Spanish (Dominican Republic)'],
                ['language' => 'ES-UY', 'name' => 'Spanish (Uruguay)'],
                ['language' => 'ES-PR', 'name' => 'Spanish (Puerto Rico)'],
                ['language' => 'ES-GT', 'name' => 'Spanish (Guatemala)'],
                ['language' => 'ES-CR', 'name' => 'Spanish (Costa Rica)'],
                ['language' => 'ES-ES', 'name' => 'Spanish (Spain)'],
                ['language' => 'ES-CO', 'name' => 'Spanish (Colombia)'],
                ['language' => 'FA-AF', 'name' => 'Persian (Afghanistan)'],
                ['language' => 'FR-CA', 'name' => 'French (Canada)'],
                ['language' => 'NL-FORMAL', 'name' => 'Dutch (Formal)'],
                ['language' => 'NL-BE', 'name' => 'Dutch (Belgium)'],
                ['language' => 'PT-PT-AO90', 'name' => 'Portuguese (Portugal, AO90)'],
                ['language' => 'PT-PT', 'name' => 'Portuguese (Portugal)'],
                ['language' => 'PT-AO', 'name' => 'Portuguese (Angola)'],
                ['language' => 'PT-BR', 'name' => 'Portuguese (Brazil)'],
                ['language' => 'TA-LK', 'name' => 'Tamil (Sri Lanka)'],
                ['language' => 'ZH-TW', 'name' => 'Chinese (Taiwan)'],
                ['language' => 'ZH-HK', 'name' => 'Chinese (Hong Kong)'],
                ['language' => 'ZH-CN', 'name' => 'Chinese (China)']
            ];
        
            $supported_languages = array();
            foreach ($supported_languages_data as $data_entry) {
                $supported_languages[] = strtolower($data_entry['language']);
            }
        
            return apply_filters('trp_deepl_supported_languages', $supported_languages);
            
            
            
            // ori:
            $response = array(
                'body' => '[{"language":"AR","name":"arabic"},{"language":"BG","name":"Bulgarian"},{"language":"CS","name":"Czech"},{"language":"DA","name":"Danish"},{"language":"DE","name":"German"},{"language":"EL","name":"Greek"},{"language":"EN","name":"English"},{"language":"ES","name":"Spanish"},{"language":"ET","name":"Estonian"},{"language":"FI","name":"Finnish"},{"language":"FR","name":"French"},{"language":"HU","name":"Hungarian"},{"language":"ID","name":"Indonesian"},{"language":"IT","name":"Italian"},{"language":"JA","name":"Japanese"},{"language":"KO","name":"Korean"},{"language":"LT","name":"Lithuanian"},{"language":"LV","name":"Latvian"},{"language":"NB","name":"Norwegian"},{"language":"NL","name":"Dutch"},{"language":"PL","name":"Polish"},{"language":"PT","name":"Portuguese"},{"language":"RO","name":"Romanian"},{"language":"RU","name":"Russian"},{"language":"SK","name":"Slovak"},{"language":"SL","name":"Slovenian"},{"language":"SV","name":"Swedish"},{"language":"TR","name":"Turkish"},{"language":"UK","name":"Ukrainian"},{"language":"ZH","name":"Chinese"}]'
            );

            $data                = json_decode( $response['body'] );
            $supported_languages = array();
            foreach ( $data as $data_entry ) {
                $supported_languages[] = strtolower( $data_entry->language );
            }
            return apply_filters( 'trp_deepl_supported_languages', $supported_languages );
        }

        return array();
    }


    public function get_supported_languages_ori(){
        if ( $this->get_api_key() ) {

            $request_headers = [
                'Referer' => $this->get_referer(),
                'Authorization' => "DeepL-Auth-Key {$this->get_api_key()}"
            ];

            $response = wp_remote_post( "{$this->get_api_url()}/languages", array(
                    'method'  => 'POST',
                    'timeout' => 45,
                    'headers' => $request_headers,
                )
            );

            if ( is_array( $response ) && !is_wp_error( $response ) && isset( $response['response'] ) &&
                isset( $response['response']['code'] ) && $response['response']['code'] == 200 ) {
                $data                = json_decode( $response['body'] );
                $supported_languages = array();
                foreach ( $data as $data_entry ) {
                    $supported_languages[] = strtolower( $data_entry->language );
                }
                return apply_filters( 'trp_deepl_supported_languages', $supported_languages );
            }
        }

        return array();
    }

    public function get_engine_specific_language_codes($languages){

        $iso_translation_codes = $this->trp_languages->get_iso_codes($languages);
        $engine_specific_languages = array();
        foreach( $languages as $language ) {
            /* All combinations of source and target languages are supported.
            Target language code can be country specific. Source language code is not. So the source language code is used here.
            */
            $engine_specific_languages[] = apply_filters( 'trp_deepl_source_language', $iso_translation_codes[ $language ], $language, null );
        }
        return $engine_specific_languages;
    }

    public function get_api_url(){
       if( isset( $this->settings['trp_machine_translation_settings']['deepl-api-type'] ) && $this->settings['trp_machine_translation_settings']['deepl-api-type'] == 'free' )
           return 'https://api-free.deepl.com/v2';

       return 'https://api.deepl.com/v2';
    }

    public function check_api_key_validity() {

        $machine_translator = $this;
        $translation_engine = $this->settings['trp_machine_translation_settings']['translation-engine'];
        $api_key            = $machine_translator->get_api_key();

        $is_error       = false;
        $return_message = '';

        if ( 'deepl' === $translation_engine && $this->settings['trp_machine_translation_settings']['machine-translation'] === 'yes') {

            if ( isset( $this->correct_api_key ) && $this->correct_api_key != null ) {
                return $this->correct_api_key;
            }

            if ( empty( $api_key ) ) {
                $is_error       = true;
                $return_message = __( 'Please enter your DeepL API key.', 'translatepress-multilingual' );
            } else {
                // Perform test.
                $is_error = false;
                $response = $machine_translator->test_request();
                $code     = wp_remote_retrieve_response_code( $response );
                if ( 200 !== $code ) {

                    $translate_response = TRP_IN_DeepL::deepl_response_codes( $code );

                    $is_error       = true;
                    $return_message = $translate_response['message'];
                }
            }
            $this->correct_api_key = array(
                'message' => $return_message,
                'error'   => $is_error,
            );
        }

        return array(
            'message' => $return_message,
            'error'   => $is_error,
        );
    }

    /*
     * Sort the inputed array in order to get the correct glossary_id necessary
     */
    public function sort_the_user_input_data_for_glossary( $array_of_values, $current_source_lang, $current_target_lang ){

        if ( is_array( $array_of_values ) ){
            foreach ( $array_of_values as $source_language => $target_gloss_id_pairs ){
                if ( strtolower( $source_language ) == $current_source_lang ){
                    foreach ( $target_gloss_id_pairs as $target_language => $glossary_id ){
                        if ( strtolower( $target_language ) == $current_target_lang ){

                            return $glossary_id;

                        }
                    }
                }
            }
        }

        return false;
    }

}
