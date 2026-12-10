# TranslateTitlesCN

`TranslateTitlesCN` 是一个为 [FreshRSS](https://github.com/FreshRSS/FreshRSS) 开发的插件，它能够将指定订阅源中的文章标题翻译成中文。用户可以选择使用 DeeplX、谷歌翻译、LibreTranslate 或 Gemini 服务来完成翻译。

原项目：[TranslateTitlesCN](https://github.com/jacob2826/FreshRSS-TranslateTitlesCN)，我在此基础上添加了以下功能：

- 现在支持 LibreTranslate 翻译服务。
- 修复了自动刷新时无法翻译的问题。
- 新增自动检测功能：自动识别非中文标题并翻译，无需手动配置每个订阅源。

## 参考图

<img src="https://github.com/yarin-zhang/FreshRSS-TranslateTitlesCN/blob/main/img/screenshot-20241115-214506.png" width="300px"/>

<img src="https://github.com/yarin-zhang/FreshRSS-TranslateTitlesCN/blob/main/img/screenshot-20241115-215959.png" width="300px"/>

## 安装方法

1. 下载 `TranslateTitlesCN` 插件。
2. 将`TranslateTitlesCN`文件夹放置在您的 FreshRSS 实例的 `./extensions` 目录下。
3. 登录到您的 FreshRSS 实例。
4. 进入管理面板，然后导航到“扩展”部分。
5. 在插件列表中找到 `TranslateTitlesCN`，点击“启用”。

## 使用方法

安装并启用插件后，进入插件的配置页面进行相关设置。在这里，您可以：

- **选择翻译服务**：您可以选择 DeeplX、谷歌翻译、LibreTranslate 或 Gemini 作为翻译服务提供者。
  - **DeeplX**：使用 DeeplX 服务进行翻译时，
    - 您可以选择部署 [DeeplX](https://github.com/OwO-Network/DeepLX/) 项目，并在插件配置中提供 DeeplX API 地址。默认地址为 `http://localhost:1188/translate`。
    - 或您可以使用其他人已部署好的 DeeplX 服务的 API 地址，如 `https://api.deeplx.fun/translate`。
  - **谷歌翻译**：选择谷歌翻译服务不需要额外配置。
  - **LibreTranslate**：使用 LibreTranslate 服务时，
    - 您可以自行部署 [LibreTranslate](https://github.com/LibreTranslate/LibreTranslate) 服务，这是一个开源的离线翻译服务，可以有效避免网络不佳导致无法翻译的情况。
    - 您也可以选择使用别人部署好的公共实例。
    - 需要在插件配置中设置 LibreTranslate 服务器地址，例如 `https://libretranslate.com/`。
    - 如果您的 LibreTranslate 服务器需要 API Key，请在配置中填写。
    - 公共实例列表可参考：[LibreTranslate 公共实例](https://github.com/LibreTranslate/LibreTranslate#mirrors)
  - **Gemini**：将 Gemini API Key 保存为 FreshRSS 数据目录下的 `secrets/gemini-api-key`。文件应仅允许 FreshRSS 的运行账号读取，例如作为容器的只读凭据文件。然后在插件设置选择 Gemini 3.1 Flash-Lite。
  - Gemini 将标题和一小段摘要发送给 Gemini API。译文在前，原文在后。请求失败或没有有效译文时保留原文，刷新继续进行。

### Gemini后台翻译（可选）

为要使用后台翻译的用户，创建 `DATA_PATH/users/<用户>/translate-titles-gemini`，仅授予FreshRSS运行账号访问权限。用同一账号每分钟运行一次 `php TranslateTitlesCN/cli/gemini-worker.php <用户>`，容器外安装可用 `FRESHRSS_ROOT` 指向FreshRSS根目录。未创建队列目录时保留原来的同步翻译行为。

文章先以原题入库，后台最多同时翻译4条，每轮最多请求12次，仅在原标题和文章版本未变时回填双语标题。收到429时停止发新请求，至少等60秒并遵循服务端的 `Retry-After`，结果不明的请求不自动重发。已收到的译文先保存在队列中，暂时性写库失败仅重试回填，不再次调用Gemini。队列任务保留最多24小时。按译文关键词过滤或按标题自动标记已读的规则，入库时只能看到原文。
- **为每个订阅源设置翻译模式**：
  - **自动检测**（默认）：自动识别非中文标题并翻译，中文标题保持不变。
  - **强制翻译**：无论什么语言都进行翻译。
  - **不翻译**：跳过该订阅源，不进行任何翻译。

### SQLite标题回填排查

如果后台日志显示已发出请求（`sent>0`）但始终没有回填（`translated=0`），请确保已部署修复版。旧版在SQLite上直接比较二进制文章哈希和队列中的十六进制文本，导致回填条件不匹配。修复版统一哈希编码，仍核对文章ID、原标题和版本。旧版已清掉的任务不会自动恢复，应只将确认受影响、尚未翻译的条目重新入队。

## 注意事项

- 使用 DeeplX 服务时，请确保 DeeplX 项目已正确部署，且 API 地址设置正确。
- 为防止频繁请求 DeeplX 导致 IP 被封禁，请谨慎使用。
- 本插件仅适用于 FreshRSS，确保您的 FreshRSS 版本与插件兼容。

## 相关教程

- [如何通过 Docker 部署 FreshRSS 服务，实现 RSS 自由](https://utgd.net/article/20972)
- [FreshRSS 插件配合 LibreTranslate 实现纯本地的 RSS 标题翻译](https://utgd.net/article/20973)

## 贡献

如果您对 `TranslateTitlesCN` 有任何改进建议或想要贡献代码，请通过 GitHub 仓库提交 Pull Request 或 Issue。

## 许可

该项目根据 [GNU General Public License v3.0](https://www.gnu.org/licenses/gpl-3.0.en.html) 开源。

> **声明**: 本项目在开发过程中大量使用了 [ChatGPT](https://chat.openai.com/)，特此对 [OpenAI](https://openai.com) 表示感谢。
