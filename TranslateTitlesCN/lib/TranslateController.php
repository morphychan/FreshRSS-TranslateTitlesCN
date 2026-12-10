<?php
require_once __DIR__ . '/TranslationService.php';

class TranslateController {
    public function translateTitle($title, $context = '') {
        if (empty($title)) {
            error_log("TranslateTitlesCN: Empty title provided");
            return '';
        }

        $serviceType = FreshRSS_Context::$user_conf->TranslateService ?? 'google';
        $translationService = new TranslationService($serviceType);
        if ($serviceType === 'gemini') {
            return $translationService->translate($title, $context);
        }

        $translatedTitle = '';
        $attempts = 0;
        $maxAttempts = 3;
        $primaryMaxAttempts = $serviceType === 'deeplx' ? $maxAttempts - 1 : $maxAttempts;
        $sleepTime = 1; // 初始等待时间

        error_log("TranslateTitlesCN: Service: " . $serviceType . ", Title: " . $title);

        while ($attempts < $primaryMaxAttempts) {
            $attempts++;
            try {
                $translatedTitle = $translationService->translate($title);
                if (!empty($translatedTitle) && $translatedTitle !== $title) {
                    error_log("TranslateTitlesCN: Translation successful: " . $translatedTitle);
                    break;
                }
                $translatedTitle = '';
                error_log("TranslateTitlesCN: Empty translation result on attempt " . $attempts);
            } catch (Exception $e) {
                error_log("TranslateTitlesCN: Translation error on attempt " . $attempts . " - " . $e->getMessage());
            }

            if ($attempts < $primaryMaxAttempts) {
                sleep($sleepTime);
                $sleepTime *= 2; // 每次失败后增加等待时间
            }
        }

        // DeepLX 最多尝试两次，最后一次总额度用于谷歌翻译兜底
        if (empty($translatedTitle) && $serviceType == 'deeplx' && $attempts < $maxAttempts) {
            $attempts++;
            error_log("TranslateTitlesCN: DeeplX failed, falling back to Google Translate");
            $translationService = new TranslationService('google');
            try {
                $translatedTitle = $translationService->translate($title);
                if (!empty($translatedTitle) && $translatedTitle !== $title) {
                    error_log("TranslateTitlesCN: Google Translate fallback successful: " . $translatedTitle);
                } else {
                    $translatedTitle = '';
                }
            } catch (Exception $e) {
                error_log("TranslateTitlesCN: Google Translate fallback failed - " . $e->getMessage());
            }
        }

        // 翻译失败时由调用方保留原始标题
        if (empty($translatedTitle)) {
            error_log("TranslateTitlesCN: All translation attempts failed, leaving title unchanged");
            return '';
        }

        return $translatedTitle;
    }
}
