=== 葫芦侠采集发布 ===
Contributors: yg
Tags: crawler, huluxia, auto-post, zibll, 采集
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 1.19.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

自动采集葫芦侠三楼论坛帖子并发布为 WordPress 文章，适配子比(Zibll)主题。

== Description ==

* 多板块采集，支持标题白名单/黑名单过滤
* WP-Cron 定时发布，也可在后台手动触发
* 伪原创：本地同义词改写 / 段落扰动 / AI（OpenAI 兼容接口）深度改写
* 图片策略：跟随站点上传机制（本地或 OSS/COS 储存桶），或保持远程外链
* postID 去重，已发布帖子自动跳过
* 运行日志记录

== Installation ==

1. 上传插件目录到 `wp-content/plugins/huluxia2wp`，或在后台「插件 → 安装插件 → 上传插件」上传 zip。
2. 激活插件。
3. 后台左侧「葫芦侠采集」菜单内配置板块、分类、间隔并保存。
4. 点击「立即运行」测试一批。

== Frequently Asked Questions ==

= 图片会存到哪里？ =

跟随站点上传机制。站点是本地存储就存本地 uploads；安装了储存桶插件（OSS/COS/七牛/S3 等）则自动上传到储存桶。也可切换为「保持远程外链」。

= WP-Cron 不执行怎么办？ =

低流量站点 WP-Cron 可能不触发。加系统级 cron：`*/30 * * * * curl -s https://你的域名/wp-cron.php > /dev/null`

= 1.7.3 =
* 自动保存改为即时提交：改一项立即保存一项（去掉防抖等待）
* 保存改走 admin-ajax 自定义接口，修复部分环境下 options.php 404
* 在途保存期间的新改动会在上一次完成后自动补存

= 1.7.2 =
* 设置自动保存：改动任一设置项 0.8 秒后自动提交，无需点击保存按钮
* 右下角 toast 提示保存结果，表单底部显示保存状态
* 保存过程走 fetch 异步提交（options.php），不刷新页面

= 1.7.1 =
* 修复关键 BUG：在「内容处理 / 子比适配」页签保存会把采集板块清空，导致之后采集 0 篇 —— 现在跨页签保存保留板块设置
* 采集结果增加原因明细：重复 N / 无下载链接 M / 正文不足 K 等，直接显示在保存提示与运行日志
* 修复 sanitize 循环对数组键的 PHP 8 警告
* 板块无数据时写日志提示

= 1.7.0 =
* 自动创建 WP 分类：按葫芦侠板块名创建并归类，与固定分类共存
* 自动创建子比专题（topics 分类法）：板块名为主专题，标题【标签】为子专题
* 标题【标签】三种去向可配：板块子分类 / 子专题 / 普通文章标签
* 子比适配页新增「分类与专题自动创建」设置卡片

= 1.6.0 =
* 后台重设计：四个页签（采集设置/内容处理/子比适配/运行日志）+ 卡片式布局
* 新增内容过滤：自动删除版权声明行、广告推广行（内置规则 + 自定义正则）、网盘推广链接
* 新增跳过规则：无下载链接/无图片/正文过短的帖子自动跳过
* 图片改用 core/gallery 图库块：先入库拿附件 ID，Gutenberg 中可调列数、逐张编辑
* 下载按钮默认隐藏模式改为付费阅读可见，付费属性默认开启
* 版权尾注改为可选（默认关闭）

= 1.5.0 =
* 按子比主题未混淆源码校准：隐藏内容改用 zibllblock/hide-content 完整块 markup（含 div+span 包装）
* 按子比源码校准高亮代码块：属性名改用 c_language，补齐 data-enlighter-* 系列属性
* 按 WP 核心规范校准区块 markup：改用 get_comment_delimited_block_content() 生成，属性自动转义
* 修复 core/buttons 缺少 wrapper div 导致子块结构错位
* 修复 core/image 缺少 alt 与 wp-image-{id} class 导致「块无效」
* 修复 core/heading 缺少 wp-block-heading class
* 修复 Cron/CLI 上下文 KSES 过滤块属性的问题：采集时临时切换管理员身份
* 付费 meta 关闭态改用 pay_type='no'，并补齐 pay_download 的 icon/class 字段

= 1.4.0 =
* Gutenberg 兼容：文章以真正的区块 markup 落库（段落/标题/列表/图片/代码/按钮），可用行内编辑、列表视图、块样式面板
* 子比隐藏内容：下载链接用 [hidecontent] 短代码包裹，支持 付费阅读/评论/登录/VIP1/VIP2/密码 六种可见模式
* 子比高亮代码块：资源信息用 zibllblock/enlighter 块输出（pre>code.gl），跟随主题 EnlighterJS 高亮
* 子比文章付费属性：按官方 posts_zibpay 结构写入（pay_type/pay_modo/pay_price/vip_1_price/vip_2_price/pay_download）
* 新增后台「结构预览」：抓一篇真实帖子生成预览，查看实际写入的区块 markup 与前台渲染效果
* 图片入库后自动回写 core/image 块的 url 与附件 id，Gutenberg 中图片可正常编辑

= 1.3.0 =
* 修复后台保存设置时提示「您点击的链接已过期」：nonce action 与 settings_fields 不匹配
* 修复保存后设置被清空：改为单个数组型 option（hlx_options）+ Settings API 标准流程
* 表单指向 options.php，字段名统一为 hlx_options[...]
* 新增旧版本独立 option 自动迁移
* 新增空提交保护，避免设置被意外清空

= 1.2.0 =
* 最低要求提升至 PHP 8.0 / WordPress 6.0
* 全量类型声明（标量类型 + 联合返回类型 int|false、?array）
* 设置保存逻辑改用 PHP 8 match 表达式，移除 switch
* 移除 PHP 7 兼容降级分支（mb_stripos 检测），改用 str_contains
* 重写 hlx_opt 的静态缓存为全局缓存 + 显式失效

= 1.1.0 =
* 重构为标准插件结构：独立设置项、Settings API、文本域国际化
* 修复全局函数命名冲突（set_post_thumbnail_from_url → hlx_set_thumbnail）
* 修复 Cron 自定义间隔注册时机
* 增加运行防重入锁
* 补充 uninstall.php / index.php / readme.txt
