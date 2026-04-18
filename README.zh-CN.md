# uax/webman-migrate

适用于 Webman 项目的 Laravel 风格迁移命令包。

English version: [README.md](./README.md).

## 功能说明

本包直接在包内部提供命令，不会把命令 PHP 文件复制到宿主项目中。

可用命令：

- `make:migration`
- `migrate`
- `migrate:rollback`
- `migrate:status`
- `migrate:publish`

## 安装

在 Webman 项目中通过 Composer 安装：

```bash
composer require uax/webman-migrate
```

安装完成后，Webman 插件安装钩子只会创建用于注册命令的插件配置文件：

- `config/plugin/uax/webman-migrate/app.php`
- `config/plugin/uax/webman-migrate/command.php`

本包不会自动把迁移模板或迁移目录发布到项目中。

## 发布项目资源

当宿主项目需要本地模板或迁移目录时，再手动发布：

```bash
php webman migrate:publish
```

会发布以下资源：

- `databases/stubs/migration.stub`
- `databases/stubs/migration.create.stub`
- `databases/stubs/migration.update.stub`
- `databases/migrations/.gitkeep`

如果需要覆盖已发布文件：

```bash
php webman migrate:publish --force
```

## 卸载行为

当通过 Composer 卸载本包时：

```bash
composer remove uax/webman-migrate
```

卸载钩子会删除：

- `config/plugin/uax/webman-migrate/app.php`
- `config/plugin/uax/webman-migrate/command.php`
- 由本包发布且未被修改的资源文件

不会无条件删除已经被项目修改过的已发布文件。
