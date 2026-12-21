# 独立站发布模板（newproject）

这是一套从 `project/` 整理出来的 **空白、可配置、已脱敏** 的独立站发布模板：

- **A 站**：展示 / 来源订单站，来自原 A 站主题与 MU 插件，目录与主题已中性化为 `wordpress/site-a/`。
- **B 站**：收款 / 安全站，来自原 B 站主题、React 源码与 MU 插件，目录与主题已中性化为 `wordpress/site-b/`。
- **RRS**：`routing/rrs/gateway/` 网关，`routing/rrs/saas/` 管理控制面。
- **可选 Traffic Router**：`routing/traffic-router/`，Cloudflare Worker + 控制 API 源码，独立于 RRS 网关，不启用不影响发布。
- **WordPress 共用插件**：`wordpress/plugin/`，包含跨站支付、后台互通、FlyPay、PayPal WhatsApp、Meta Pixel、共用 MU 插件与叮单来啦。

原 `project/` 中的文件没有修改，也没有被删除。所有真实线上配置、密钥、数据库、备份、日志、旧部署脚本都没有带入本目录；需要新站点自己填写并生成。

## 直接开始

```bash
cd newproject

# 1) 从空白模板创建新站配置
cp config/site.env.example config/site.env
$EDITOR config/site.env              # 至少填写 SITE_ID / ADMIN_EMAIL / 三个 URL

# 2) 渲染本地环境、RRS 配置、可选 SaaS 环境；自动生成随机密钥
python3 scripts/init-site.py

# 3) 查看生成结果（不会打印密钥值）
python3 scripts/validate-template.py
```

初始化脚本生成的敏感文件权限为 `600`，并且已被 `.gitignore` 忽略：

- `config/generated/secrets.env`：新站随机凭据总表（支付共享密钥、回跳签名密钥、B 站账号加密密钥、RRS 密钥、管理员初始密码等）。
- `wordpress/site-a/.env`、`wordpress/site-b/.env`：两站的本地数据库与 WP 初始化凭据。
- `routing/rrs/gateway/config.json`、`routing/rrs/gateway/.env`：由 `config/rrs.config.template.json` 填出的新配置。
- `routing/rrs/saas/.env`、`routing/rrs/saas/deploy/.env`：仅在 `SAAS_ADMIN_EMAIL` 非空时生成。

重复运行 `init-site.py` 会复用已有随机密钥，不会无提示轮换。

## 本地预览

要求 Docker Desktop / Docker Engine，以及 WordPress + WooCommerce 所需的镜像拉取网络。

```bash
# A 站：默认 http://localhost:8092/ ，后台 /wp-admin/
bash wordpress/site-a/scripts/start.sh

# B 站：默认 http://localhost:8094/ ，后台 /wp-admin/
bash wordpress/site-b/scripts/start.sh
```

启动脚本会自动创建数据库、安装 WordPress、安装并启用 WooCommerce、启用对应主题。支付、后台互通、PayPal、FlyPay 等插件默认**未配置**，不会产生真实收款。

网关：

```bash
cd routing/rrs/gateway
docker compose up -d --build
curl -fsS http://127.0.0.1:8081/health
```

可选 SaaS 控制面（先填了 `SAAS_ADMIN_EMAIL` 和 `SAAS_BASE_URL` 并重新运行初始化）：

```bash
cd routing/rrs/saas
docker compose up -d --build
# 本机控制台：http://127.0.0.1:8090/ ，账号与初始密码在 .env
```

## 目录结构

```text
newproject/
├── README.md
├── config/
│   ├── site.env.example                 # 新站输入总表（空白）
│   └── rrs.config.template.json         # RRS 网关配置模板（密钥/目标/siteDomains 为空）
├── scripts/
│   ├── init-site.py                     # 生成站点、profile、RRS、SaaS 配置
│   └── validate-template.py             # 扫描旧配置/凭据/模板完整性
├── wordpress/
│   ├── site-a/                          # A 站主题 + MU 插件 + 本地 Compose
│   ├── site-b/                          # B 站主题 + MU 插件 + React 源码 + 本地 Compose
│   └── plugin/                          # 7 组共用 WordPress 插件/模块
├── routing/
│   ├── rrs/
│   │   ├── gateway/                     # RRS Go 网关 + 空白配置模板的渲染目标
│   │   └── saas/                        # RRS 控制面 Go + React 源码 + 本地/生产 Compose 模板
│   └── traffic-router/                  # 可选流量路由源码（Worker/控制 API/规则引擎）
└── docs/
    ├── 01-目录结构与模块说明.md
    ├── 02-新站初始化与本地启动.md
    ├── 03-发布上线与验收.md
    └── 04-清空项与保留项.md
```

## 配置清空边界（先看这一节）

**已经清空 / 不包含：**

- A/B 两站的 `.env`、数据库、备份、安装日志、生产访问记录与本地安装管理员凭据。
- A/B 原有生产域名、旧服务器 IP、证书私钥、ACME/Tunnel 部署脚本、旧品牌生产跳转与旧政策内容页。
- A 的旧 WhatsApp 电话、旧客服邮箱、旧政策页内容、旧编译产物。
- B 的旧公司名称/地址/电话、旧客服邮箱、旧商品原始来源图、旧品牌迁移/建店脚本、旧 ZIP 与日志。
- RRS 的生产 `config.json`、`config.form-a.json`、`runtime.json`、旧网关可执行文件、本机 `.local/`、更新日志与旧部署记录。
- RRS SaaS 的真实 `.env`、旧生产配置、旧固定注册码、旧部署脚本与浏览器测试脚本。
- 插件测试目录、真实 Meta Token/像素 ID、旧测试用固定注册码/默认号码、旧域名默认值与示例凭据。

**作为示例保留、发布前必须替换：**

- A/B 主题的示例业务文案、示例商品图/视频/视频封面、示例政策与示例目录数据；A 站还保留了可选的 `/sk` 示例模块。
- B 主题的示例静态品牌图、React 首页示例文案与预构建资源。
- 代码内部沿用的文本域、命名空间、选项名（如 `ozkamagra`、`alder-hide` 等）属于兼容性代码标识，不代表旧站点配置。

本模板只负责“把站点和路由搭起来”的代码与配置框架，不会自动生成合法合规的商品、政策、税务或支付主体资料；这些必须由运营方在发布前填写并审核。详细清单见 [清空项与保留项](docs/04-清空项与保留项.md)。

## 下一步文档

1. [目录结构与模块说明](docs/01-目录结构与模块说明.md)
2. [新站初始化与本地启动](docs/02-新站初始化与本地启动.md)
3. [发布上线与验收](docs/03-发布上线与验收.md)
4. [清空项与保留项](docs/04-清空项与保留项.md)

发布前最后运行一次模板校验（初始化前要求 clean）：

```bash
# 仍是空白模板时
python3 scripts/validate-template.py --clean

# 初始化后可做敏感残留与结构检查（不要求 clean）
python3 scripts/validate-template.py
```
