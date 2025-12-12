<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TRP_HHGFOTR_Zhipu_Machine_Translator extends TRP_Machine_Translator {

    private $api_endpoint;
    private $config;

    public function __construct( $settings ) {
        parent::__construct( $settings );
        
        $selected_model = $this->get_selected_model();
        
        $this->api_endpoint = 'https://open.bigmodel.cn/api/paas/v4/chat/completions';
        
        $this->config = $this->get_optimized_config( $selected_model );
    }

    private function get_optimized_config( $model ) {
        $base_config = array(
            'chunk_size' => 30,
            'timeout' => 60,
            'max_tokens' => 16384,
            'temperature' => 0.01,
            'top_p' => 0.95
        );

        if ( strpos( $model, 'glm-4-flashx' ) !== false ) {
            $base_config['chunk_size'] = 30;
            $base_config['timeout'] = 60;
            $base_config['max_tokens'] = 16384;
            $base_config['temperature'] = 0.005;
        }

        if ( strpos( $model, 'glm-4-flash-250414' ) !== false ) {
            $base_config['chunk_size'] = 30;
            $base_config['timeout'] = 60;
            $base_config['max_tokens'] = 16384;
            $base_config['temperature'] = 0.005;
        }

        return $base_config;
    }

    public function send_request( $source_language, $target_language, $strings_array ) {
        $api_key = $this->get_api_key();
        if ( empty( $api_key ) ) {
            return new WP_Error( 'no_api_key', 'ZhiPu AI API The key cannot be empty' );
        }
        
        $api_key = trim( $api_key );

        $prompt = $this->build_translation_prompt( $source_language, $target_language, $strings_array );
        
        $request_body = array(
            'model' => $this->get_selected_model(),
            'messages' => array(
                array(
                    'role' => 'system',
                    'content' => 'Your a professional translation assistant specializing in translating text from ' . $source_language . ' Translate into ' . $target_language . '. Please strictly follow the following rules: 1. 100% retain all original HTML formatting; 2. do not translate the URL links, only the text content; 3. return the translated text, one per line; 4. 100% maintain the same structure as the original text; 5. you only need to translate the text, do not add any explanations or hints.'
                ),
                array(
                    'role' => 'user',
                    'content' => $prompt
                )
            ),
            'stream' => false
        );

        $referer = $this->get_referer();

        $response = wp_remote_post( $this->api_endpoint, array(
            'headers' => array(
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $api_key
            ),
            'body' => wp_json_encode( $request_body ),
            'timeout' => 60
        ));

        return $response;
    }

    private function build_translation_prompt( $source_language, $target_language, $strings_array ) {
        $prompt = "Please translate the following {$source_language} Text translation into {$target_language}：\n\n";
        
        $counter = 1;
        foreach ( $strings_array as $string ) {
            $prompt .= $counter . ". " . $string . "\n";
            $counter++;
        }
        
        $prompt .= "\nPlease return the translations in strict numbered order, one translation per line.";
        
        return $prompt;
    }

    private function parse_translation_response( $response_text, $original_strings ) {
        $translations = array();
        $lines = explode( "\n", trim( $response_text ) );
        $translation_lines = array();
        
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( empty( $line ) ) continue;
            
            if ( preg_match( '/^\d+\.\s*(.+)$/', $line, $matches ) && !empty(trim($matches[1])) ) {
                $translation_lines[] = trim($matches[1]);
            }
        }
        
        if ( count($translation_lines) < count($original_strings) ) {
            $translation_lines = array();
            foreach ( $lines as $line ) {
                $line = trim( $line );
                
                if ( empty( $line ) || 
                     preg_match('/^(translate|translation|rules?|from|to|here|output):/i', $line) ||
                     preg_match('/^(translat|rules|preserve|don\'t)/i', $line) ||
                     strlen($line) < 2 ) {
                    continue;
                }

                $translation_lines[] = $line;
            }
        }

        $original_count = count( $original_strings );
        for ( $i = 0; $i < $original_count; $i++ ) {
            if ( isset( $translation_lines[$i] ) && !empty( trim($translation_lines[$i]) ) ) {
                $cleaned_translation = trim($translation_lines[$i]);

                if ( strlen($cleaned_translation) > 1 && !preg_match('/^\d+\.?$/', $cleaned_translation) ) {
                    $translations[] = $cleaned_translation;
                } else {
                    $translations[] = $original_strings[$i];
                }
            } else {
                $translations[] = $original_strings[$i];
            }
        }
        
        return $translations;
    }

    public function translate_array( $new_strings, $target_language_code, $source_language_code = null ) {
        if ( $source_language_code == null ) {
            $source_language_code = $this->settings['default-language'];
        }
        
        if( empty( $new_strings ) || !$this->verify_request_parameters( $target_language_code, $source_language_code ) )
            return array();

        $source_language = $this->machine_translation_codes[$source_language_code];
        $target_language = $this->machine_translation_codes[$target_language_code];

        $translated_strings = array();

        $chunk_size = $this->get_optimal_chunk_size( $new_strings );
        $new_strings_chunks = array_chunk( $new_strings, $chunk_size, true );
        
        foreach( $new_strings_chunks as $new_strings_chunk ) {
            $response = $this->send_request( $source_language, $target_language, $new_strings_chunk );
            
            if ( is_wp_error( $response ) ) {
                $translated_strings = array_merge( $translated_strings, $new_strings_chunk );
                continue;
            }

            $response_body = wp_remote_retrieve_body( $response );
            $response_code = wp_remote_retrieve_response_code( $response );

            if ( $response_code !== 200 ) {
                $translated_strings = array_merge( $translated_strings, $new_strings_chunk );
                continue;
            }

            $response_data = json_decode( $response_body, true );
            
            if ( ! $response_data || ! isset( $response_data['choices'][0]['message']['content'] ) ) {
                $translated_strings = array_merge( $translated_strings, $new_strings_chunk );
                continue;
            }

            $response_text = $response_data['choices'][0]['message']['content'];
            $chunk_values = array_values( $new_strings_chunk );
            $chunk_translations = $this->parse_translation_response( $response_text, $chunk_values );
            
            $i = 0;
            foreach ( $new_strings_chunk as $key => $old_string ) {
                if ( isset( $chunk_translations[$i] ) && !empty( $chunk_translations[$i] ) ) {
                    $translated_strings[ $key ] = $chunk_translations[$i];
                } else {
                    $translated_strings[ $key ] = $old_string;
                }
                $i++;
            }
        }

        return $translated_strings;
    }

    public function test_request() {
        return $this->send_request( 'English', 'Chinese', array( 'Hello, Huanyin Blog' ) );
    }

   
    public function get_api_key() {
        if ( isset( $this->settings['trp_machine_translation_settings']['hhgfotr-zhipu-key'] ) ) {
            return $this->settings['trp_machine_translation_settings']['hhgfotr-zhipu-key'];
        }
        return isset( $this->settings['trp_machine_translation_settings']['hhg-zhipu-key'] ) ? $this->settings['trp_machine_translation_settings']['hhg-zhipu-key'] : false;
    }

    public function get_selected_model() {
        if ( isset( $this->settings['hhgfotr-zhipu-model'] ) && !empty( $this->settings['hhgfotr-zhipu-model'] ) ) {
            return $this->settings['hhgfotr-zhipu-model'];
        }
        
        if ( isset( $this->settings['trp_machine_translation_settings']['hhgfotr-zhipu-model'] ) && !empty( $this->settings['trp_machine_translation_settings']['hhgfotr-zhipu-model'] ) ) {
            return $this->settings['trp_machine_translation_settings']['hhgfotr-zhipu-model'];
        }

        if ( isset( $this->settings['hhg-zhipu-model'] ) && !empty( $this->settings['hhg-zhipu-model'] ) ) {
            return $this->settings['hhg-zhipu-model'];
        }
        
        if ( isset( $this->settings['trp_machine_translation_settings']['hhg-zhipu-model'] ) && !empty( $this->settings['trp_machine_translation_settings']['hhg-zhipu-model'] ) ) {
            return $this->settings['trp_machine_translation_settings']['hhg-zhipu-model'];
        }
        
        return 'glm-4-flash-250414';
    }

    public function get_available_models() {
        return array(
            'glm-4-flashx' => 'GLM-4-FlashX',
            'glm-4-flash-250414' => 'GLM-4-Flash-250414',
            'glm-4-flash' => 'GLM-4-Flash'
        );
    }

    public function get_supported_languages() {
        return array(
            'af' => 'Afrikaans',
            'sq' => 'Albanian',
            'am' => 'Amharic',
            'ar' => 'Arabic',
            'hy' => 'Armenian',
            'az' => 'Azerbaijani',
            'eu' => 'Basque',
            'be' => 'Belarusian',
            'bn' => 'Bengali',
            'bs' => 'Bosnian',
            'bg' => 'Bulgarian',
            'ca' => 'Catalan',
            'ceb' => 'Cebuano',
            'zh' => 'Chinese',
            'zh-CN' => 'Chinese (Simplified)',
            'zh-TW' => 'Chinese (Traditional)',
            'co' => 'Corsican',
            'hr' => 'Croatian',
            'cs' => 'Czech',
            'da' => 'Danish',
            'nl' => 'Dutch',
            'en' => 'English',
            'eo' => 'Esperanto',
            'et' => 'Estonian',
            'fi' => 'Finnish',
            'fr' => 'French',
            'fy' => 'Frisian',
            'gl' => 'Galician',
            'ka' => 'Georgian',
            'de' => 'German',
            'el' => 'Greek',
            'gu' => 'Gujarati',
            'ht' => 'Haitian Creole',
            'ha' => 'Hausa',
            'haw' => 'Hawaiian',
            'he' => 'Hebrew',
            'hi' => 'Hindi',
            'hmn' => 'Hmong',
            'hu' => 'Hungarian',
            'is' => 'Icelandic',
            'ig' => 'Igbo',
            'id' => 'Indonesian',
            'ga' => 'Irish',
            'it' => 'Italian',
            'ja' => 'Japanese',
            'jv' => 'Javanese',
            'kn' => 'Kannada',
            'kk' => 'Kazakh',
            'km' => 'Khmer',
            'ko' => 'Korean',
            'ku' => 'Kurdish',
            'ky' => 'Kyrgyz',
            'lo' => 'Lao',
            'la' => 'Latin',
            'lv' => 'Latvian',
            'lt' => 'Lithuanian',
            'lb' => 'Luxembourgish',
            'mk' => 'Macedonian',
            'mg' => 'Malagasy',
            'ms' => 'Malay',
            'ml' => 'Malayalam',
            'mt' => 'Maltese',
            'mi' => 'Maori',
            'mr' => 'Marathi',
            'mn' => 'Mongolian',
            'my' => 'Myanmar (Burmese)',
            'ne' => 'Nepali',
            'no' => 'Norwegian',
            'ny' => 'Nyanja (Chichewa)',
            'or' => 'Odia (Oriya)',
            'ps' => 'Pashto',
            'fa' => 'Persian',
            'pl' => 'Polish',
            'pt' => 'Portuguese',
            'pa' => 'Punjabi',
            'ro' => 'Romanian',
            'ru' => 'Russian',
            'sm' => 'Samoan',
            'gd' => 'Scots Gaelic',
            'sr' => 'Serbian',
            'st' => 'Sesotho',
            'sn' => 'Shona',
            'sd' => 'Sindhi',
            'si' => 'Sinhala (Sinhalese)',
            'sk' => 'Slovak',
            'sl' => 'Slovenian',
            'so' => 'Somali',
            'es' => 'Spanish',
            'su' => 'Sundanese',
            'sw' => 'Swahili',
            'sv' => 'Swedish',
            'tl' => 'Tagalog (Filipino)',
            'tg' => 'Tajik',
            'ta' => 'Tamil',
            'tt' => 'Tatar',
            'te' => 'Telugu',
            'th' => 'Thai',
            'tr' => 'Turkish',
            'tk' => 'Turkmen',
            'ak' => 'Twi (Akan)',
            'uk' => 'Ukrainian',
            'ur' => 'Urdu',
            'ug' => 'Uyghur',
            'uz' => 'Uzbek',
            've' => 'Venda',
            'vi' => 'Vietnamese',
            'cy' => 'Welsh',
            'xh' => 'Xhosa',
            'yi' => 'Yiddish',
            'yo' => 'Yoruba',
            'zu' => 'Zulu'
        );
    }

    public function get_engine_specific_language_codes( $languages ) {
        return $languages;
    }

    public function check_formality() {
        return false;
    }

    public function check_api_key_validity() {
        $api_key = $this->get_api_key();
        if ( empty( $api_key ) ) {
            return array(
                'error' => true,
                'message' => 'ZhiPu AI API The key cannot be empty'
            );
        }

        $response = $this->test_request();
        
        if ( is_wp_error( $response ) ) {
            return array(
                'error' => true,
                'message' => $response->get_error_message()
            );
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );

        if ( $response_code !== 200 ) {
            $error_data = json_decode( $response_body, true );
            $error_message = 'The API call parameters are wrong, please check the documentation.';
            
            if ( isset( $error_data['error']['message'] ) ) {
                $error_message = $error_data['error']['message'];
            } elseif ( isset( $error_data['error'] ) ) {
                $error_message = $error_data['error'];
            } elseif ( !empty( $response_body ) ) {
                $error_message = 'API Error: ' . $response_body;
            }
            
            return array(
                'error' => true,
                'message' => $error_message
            );
        }

        $response_data = json_decode( $response_body, true );
        
        if ( ! $response_data || ! isset( $response_data['choices'][0]['message']['content'] ) ) {
            return array(
                'error' => true,
                'message' => 'API response format error'
            );
        }

        return array(
            'error' => false,
            'message' => 'API Key validity'
        );
    }

    private function get_optimal_chunk_size( $strings_array ) {
        if ( empty( $strings_array ) ) {
            return 1;
        }
        
        $total_length = 0;
        foreach ( $strings_array as $string ) {
            $total_length += strlen( $string );
        }
        
        $average_length = $total_length / count( $strings_array );
        
        if ( $average_length > 500 ) {
            return 5;
        } elseif ( $average_length > 200 ) {
            return 10;
        } else {
            return min( $this->config['chunk_size'], count( $strings_array ) );
        }
    }

    public function check_languages_availability( $languages, $force_recheck = false ) {
        return $languages;
    }

    public function get_referer() {
        return isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
    }
} 