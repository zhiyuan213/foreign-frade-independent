# 共用 WordPress 插件 / MU 插件

本目录仅保留运行代码、必要的语言文件/模板/打包脚本。旧 README、测试目录、测试用数据库种子、旧生产部署示例与真实凭据均未复制。

| 目录 | 版本 | 用途 | 默认处理 |
| --- | --- | --- | --- |
| `payment-bridge/` | 1.5.1 | A/B 跨站 PayPal 收款、商品映射、退款/通知同步 | 挂载但不自动配置；A/B 后台「WooCommerce → 跨站支付」填写新站连接 |
| `admin-bridge/` | 1.0.1 | A/B 后台管理员同步与 SSO | 可选；需要时在两端启用并配置独立密钥 |
| `oz-flypay/` | 1.1.1 | FlyPay 跨站桥（依赖 `payment-bridge`） | 可选；必须在 B 后台配置 FlyPay 商户凭据 |
| `oz-paypal-whatsapp/` | 1.0.14 | WhatsApp 获取 PayPal 付款链接 | 默认电话号码为空，启用前在 WooCommerce 支付设置填写 |
| `meta-pixel-privacy/` | 1.1.0 | Meta Pixel + CAPI 隐私优先版本 | 像素 ID / CAPI Token 一律在 `wp-config.php` 或后台配置，模板不包含 |
| `shared-mu-plugins/` | — | 后台样式、发件人、订单号等共用 MU 插件 | 将 PHP/CSS 文件复制到 `wp-content/mu-plugins/`，不是普通插件目录 |
| `dingdanlaila/` | 1.4.2 | 订单状态微信通知的站点插件与中心服务 | 可选；先按 `config.example.json` 创建私密配置，再启动中心 |

## 打包

跨站支付：

```bash
bash wordpress/plugin/payment-bridge/scripts/package.sh
# 输出：wordpress/dist/payment-bridge-1.5.1.zip
```

其他插件可在发布机上按目录打包为 ZIP，或直接复制目录到 `wp-content/plugins/`（`shared-mu-plugins` 复制到 `wp-content/mu-plugins/`）。不要将 `.env`、`config/*.json`、`.local`、数据库或日志打进安装包。

## 配置原则

- 共用插件不会替新站生成真实收款/通知配置；需要凭据的项目在 `config/generated/secrets.env` 中生成，或由支付/通知服务商后台签发。
- `payment-bridge` 的 `OZPB_ACCOUNTS_KEY` 属于 B 站账号池加密密钥，只能放服务器端，丢失后已加密账号无法恢复，必须与数据库分开备份。
- `OZPB_RETURN_SECRET` / `RRS_PAYMENT_RETURN_SECRET` 与 A/B 后台的回跳签名密钥必须一致；`init-site.py` 会生成同一份值。
- PayPal、FlyPay、Meta CAPI、微信模板消息等第三方凭据一律不写进仓库或聊天记录。
