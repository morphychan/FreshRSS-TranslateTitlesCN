<?php
require_once __DIR__ . '/lib/TranslateController.php';
require_once __DIR__ . '/lib/GeminiQueue.php';

class TranslateTitlesExtension extends Minz_Extension {
    // 默认DeepLX API 地址
    private const ApiUrl = 'http://localhost:1188/translate';

    public function init() {
        error_log('TranslateTitlesCN: Plugin initializing...');
        
        if (!extension_loaded('mbstring')) {
            error_log('TranslateTitlesCN 插件需要 PHP mbstring 扩展支持');
        }
        
        if (php_sapi_name() == 'cli') {
            // 确保 CLI 模式下有正确的用户上下文
            if (!FreshRSS_Context::$user_conf) {
                error_log('TranslateTitlesCN: No user context in CLI mode');
                // 可能需要手动初始化用户上下文
                $username = 'default'; // 或其他用户名
                FreshRSS_Context::$user_conf = new FreshRSS_UserConfiguration($username);
                FreshRSS_Context::$user_conf->load();
            }
        }
        
        $this->registerHook('feed_before_insert', array($this, 'addTranslationOption'));
        $this->registerHook('entry_before_insert', array($this, 'translateTitle'));

        $configChanged = false;

        if (is_null(FreshRSS_Context::$user_conf->TranslateService)) {
            FreshRSS_Context::$user_conf->TranslateService = 'google';
            $configChanged = true;
        }

        if (is_null(FreshRSS_Context::$user_conf->DeeplxApiUrl)) {
            FreshRSS_Context::$user_conf->DeeplxApiUrl = self::ApiUrl;
            $configChanged = true;
        }

        if (is_null(FreshRSS_Context::$user_conf->LibreApiUrl)) {
            FreshRSS_Context::$user_conf->LibreApiUrl = 'http://localhost:5000';
            $configChanged = true;
        }

        if (is_null(FreshRSS_Context::$user_conf->LibreApiKey)) {
            FreshRSS_Context::$user_conf->LibreApiKey = '';
            $configChanged = true;
        }

        if ($configChanged) {
            FreshRSS_Context::$user_conf->save();
        }

        error_log('TranslateTitlesCN: Hooks registered');
        // error_log('TranslateTitlesCN: Current translation config: ' . json_encode(FreshRSS_Context::$user_conf->TranslateTitles));
    }

    public function handleConfigureAction() {
        // 处理配置请求
        if (Minz_Request::isPost()) {
            $translateService = Minz_Request::param('TranslateService', 'google');
            if (in_array($translateService, ['deeplx', 'google', 'libre', 'gemini'], true)) {
                FreshRSS_Context::$user_conf->TranslateService = $translateService;
            }
            
            $translateTitles = Minz_Request::param('TranslateTitles', array());
            error_log("TranslateTitlesCN: Saving translation config: " . json_encode($translateTitles));
            
            // 确保配置是数组形式
            if (!is_array($translateTitles)) {
                $translateTitles = array();
            }
            
            // 保存配置
            FreshRSS_Context::$user_conf->TranslateTitles = $translateTitles;
            
            $deeplxApiUrl = Minz_Request::param('DeeplxApiUrl', self::ApiUrl);
            FreshRSS_Context::$user_conf->DeeplxApiUrl = $deeplxApiUrl;

            $libreApiUrl = Minz_Request::param('LibreApiUrl', 'http://localhost:5000');
            FreshRSS_Context::$user_conf->LibreApiUrl = $libreApiUrl;

            $libreApiKey = Minz_Request::param('LibreApiKey', '');
            FreshRSS_Context::$user_conf->LibreApiKey = $libreApiKey;

            // 保存并记录结果
            $saveResult = FreshRSS_Context::$user_conf->save();
            error_log("TranslateTitlesCN: Config save result: " . ($saveResult ? 'success' : 'failed'));
            
            // 保存后立即验证配置
            error_log("TranslateTitlesCN: Saved config verification: " . 
                json_encode(FreshRSS_Context::$user_conf->TranslateTitles));
        }
    }

    public function handleUninstallAction() {
        // 清除所有与插件相关的用户配置
        if (isset(FreshRSS_Context::$user_conf->TranslateService)) {
            unset(FreshRSS_Context::$user_conf->TranslateService);
        }
        if (isset(FreshRSS_Context::$user_conf->TranslateTitles)) {
            unset(FreshRSS_Context::$user_conf->TranslateTitles);
        }
        if (isset(FreshRSS_Context::$user_conf->DeeplxApiUrl)) {
            unset(FreshRSS_Context::$user_conf->DeeplxApiUrl);
        }
        if (isset(FreshRSS_Context::$user_conf->LibreApiUrl)) {
            unset(FreshRSS_Context::$user_conf->LibreApiUrl);
        }
        if (isset(FreshRSS_Context::$user_conf->LibreApiKey)) {
            unset(FreshRSS_Context::$user_conf->LibreApiKey);
        }
        FreshRSS_Context::$user_conf->save();
    }

    public function translateTitle($entry) {
        // CLI 模式下的特殊处理
        if (php_sapi_name() == 'cli') {
            if (!FreshRSS_Context::$user_conf) {
                // 获取所有用户列表
                $usernames = $this->listUsers();
                foreach ($usernames as $username) {
                    // 初始化用户配置
                    FreshRSS_Context::$user_conf = new FreshRSS_UserConfiguration($username);
                    FreshRSS_Context::$user_conf->load();
                    break; // 只处理第一个用户
                }
            }
        }
        
        // 获取 Feed ID 和标题
        $feedId = $entry->feed()->id();
        $title = $entry->title();

        // 获取该 Feed 的翻译模式配置，默认为 'auto'（自动检测）
        $mode = FreshRSS_Context::$user_conf->TranslateTitles[$feedId] ?? 'auto';

        // 兼容旧版本配置：'1' -> 'always', '0'/空 -> 'auto'
        if ($mode === '1') {
            $mode = 'always';
        } elseif ($mode === '0' || $mode === '') {
            $mode = 'auto';
        }

        // 根据模式决定是否翻译
        $shouldTranslate = false;
        switch ($mode) {
            case 'always':
                // 强制翻译
                $shouldTranslate = true;
                break;
            case 'never':
                // 不翻译
                $shouldTranslate = false;
                break;
            case 'auto':
            default:
                // 自动检测：非中文则翻译
                $shouldTranslate = !$this->isChinese($title);
                break;
        }

        // 执行翻译
        if ($shouldTranslate) {
            $context = '';
            if (FreshRSS_Context::$user_conf->TranslateService === 'gemini') {
                $queue = GeminiQueue::forUser(Minz_User::name() ?? '');
                if ($queue !== null) {
                    $queue->enqueue($entry);
                    return $entry;
                }
                $context = GeminiQueue::summary($entry);
            }

            $translateController = new TranslateController();
            $translatedTitle = $translateController->translateTitle($title, $context);

            if (!empty($translatedTitle)) {
                // 将翻译后的标题放在前，原文标题放在后
                $entry->_title($translatedTitle . ' - ' . $title);
            }
        }

        return $entry;
    }

    /**
     * 检测文本是否为中文
     *
     * 通过计算中文字符在文本中的占比来判断
     * 占比超过阈值（30%）则认为是中文文本
     *
     * @param string $text 待检测的文本
     * @return bool 是否为中文文本
     */
    private function isChinese(string $text): bool {
        // 移除空格和数字，只统计有意义的字符
        $cleanText = preg_replace('/[\s\d\p{P}]/u', '', $text);

        $totalCount = mb_strlen($cleanText, 'UTF-8');
        if ($totalCount === 0) {
            return false;
        }

        // 匹配中文字符（CJK 基本汉字 + 扩展 A + 兼容汉字）
        preg_match_all('/[\x{4e00}-\x{9fff}\x{3400}-\x{4dbf}\x{f900}-\x{faff}]/u', $cleanText, $matches);
        $chineseCount = count($matches[0]);

        // 中文字符占比超过 30% 认为是中文
        return ($chineseCount / $totalCount) > 0.3;
    }

    // 添加一个辅助函数来获取用户列表
    private function listUsers() {
        $path = DATA_PATH . '/users';
        $users = array();
        if ($handle = opendir($path)) {
            while (false !== ($entry = readdir($handle))) {
                if ($entry != "." && $entry != ".." && is_dir($path . '/' . $entry)) {
                    $users[] = $entry;
                }
            }
            closedir($handle);
        }
        return $users;
    }

    public function addTranslationOption($feed) {
        $feed->TranslateTitles = '0';
        return $feed;
    }

    public function handleTestAction() {
        header('Content-Type: application/json');
        
        $text = Minz_Request::param('test-text', '');
        if (empty($text)) {
            return $this->view->_error(404);
        }

        try {
            $serviceType = FreshRSS_Context::$user_conf->TranslateService ?? 'google';
            $translationService = new TranslationService($serviceType);
            $translatedText = $translationService->translate($text);

            if (!empty($translatedText)) {
                // 返回成功页面
                $this->view->_path('configure');
                $this->view->testResult = [
                    'success' => true,
                    'message' => $translatedText
                ];
            } else {
                $this->view->_path('configure');
                $this->view->testResult = [
                    'success' => false,
                    'message' => '翻译失败'
                ];
            }
        } catch (Exception $e) {
            $this->view->_path('configure');
            $this->view->testResult = [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }
}
