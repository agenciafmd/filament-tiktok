# Laravel – TikTok

[![Downloads](https://img.shields.io/packagist/dt/agenciafmd/laravel-tiktok.svg?style=flat-square)](https://packagist.org/packages/agenciafmd/laravel-tiktok)
[![Licença](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)

Traz para o site os vídeos públicos mais recentes da conta do TikTok do cliente. O cliente conecta a conta pelo Admix
(OAuth do Login Kit), um comando agendado sincroniza os vídeos de hora em hora para o banco e as capas são baixadas para
o storage local. O frontend lê tudo do banco, sem chamar o TikTok a cada página.

## Por que precisa de autenticação

Para **listar** os vídeos de uma conta, a única API oficial é a Display API (`POST /v2/video/list/`), que exige que o
dono da conta autorize o app (escopo `video.list`). Sem autenticação só é possível embutir o widget de perfil do TikTok
(até 10 vídeos, no layout do TikTok) ou incorporar vídeo por vídeo pela URL (oEmbed).

## Requisitos

- PHP ^8.4
- Laravel ^13.0
- Filament ^5.0
- agenciafmd/filament-admix v1.x-dev | dev-master
- Scheduler da aplicação ativo (`php artisan schedule:run` a cada minuto)
- Um app no TikTok for Developers **por cliente**, aprovado com Login Kit e Display API (veja o
  [checklist](#checklist-do-app-no-tiktok-for-developers-um-por-cliente))

## Instalação

1. Instale o pacote via Composer:

```bash
composer require agenciafmd/laravel-tiktok
```

2. Execute as migrações, que criam as tabelas `tiktok_credentials`, `tiktok_accounts` e `tiktok_videos`:

```bash
php artisan migrate
```

O service provider é registrado automaticamente (package discovery). Ele carrega as migrações, as traduções, o comando
`tiktok:sync` e o agendamento dele.

## Ativando no painel

Adicione o plugin na config do admix `config/filament-admix.php`:

```php
use Agenciafmd\Tiktok\TiktokPlugin;

return [
    'plugins' => [
        TiktokPlugin::class,
    ],
];
```

O plugin adiciona ao painel o menu **Vídeos do TikTok** e a rota de retorno do OAuth (`/admix/tiktok/callback`), que
só funciona com o usuário logado no Admix.

Se o projeto usa o cache de componentes do Filament (o `filament-starter` roda `php artisan filament:optimize` no
`post-autoload-dump`), regenere o cache depois de registrar o plugin. O painel lê a lista de Resources desse cache, e
sem regenerar o menu não aparece:

```bash
php artisan filament:optimize
```

## Configuração

As credenciais do app do cliente (client key e client secret) não ficam no `.env`: são cadastradas no painel e gravadas
no banco (veja [Credenciais do app](#credenciais-do-app)).

| Config (`laravel-tiktok.*`) | Padrão | Uso |
|---|---|---|
| `scopes` | `user.info.basic`, `user.info.profile`, `video.list` | Escopos pedidos na autorização. Sem `user.info.profile`, o `username` fica nulo |
| `max_videos` | `TIKTOK_MAX_VIDEOS` ou `20` | Quantos vídeos recentes o site espelha |
| `cover_directory` | `tiktok` | Diretório das capas no disco padrão |
| `expiration_warning_days` | `14` | Antecedência do aviso de expiração da conexão no painel |
| `navigation_group` / `navigation_sort` | `null` / `7` | Posição no menu do Admix |

Para publicar o config: `php artisan vendor:publish --tag=laravel-tiktok:config`.

## Checklist do app no TikTok for Developers (um por cliente)

1. Em [developers.tiktok.com](https://developers.tiktok.com), crie um app com o **nome e o ícone do site do cliente** —
   é o que aparece na tela de autorização.
2. Adicione os produtos **Login Kit** (web) e **Display API**.
3. Peça os escopos `user.info.basic`, `user.info.profile` e `video.list`, descrevendo o uso: exibir os vídeos públicos
   da própria conta no site do cliente.
4. Cadastre as redirect URIs de produção e de homologação (HTTPS, sem query string):
   `https://{dominio}/admix/tiktok/callback`.
5. Publique no site, antes de enviar para revisão, a política de privacidade e os termos de uso, e confira que o domínio
   informado no app é o do site.
6. Cadastre o client key e o client secret no Admix, em **Vídeos do TikTok › Credenciais do app**, em cada ambiente.
7. Envie para revisão. Até a aprovação, use o modo sandbox com a conta do cliente cadastrada como usuário de teste.

A revisão leva dias: comece no início do projeto.

## Uso

### Credenciais do app

No Admix, em **Vídeos do TikTok**, a ação **Credenciais do app** abre o formulário com:

- a redirect URI do ambiente, para conferir com a cadastrada no app;
- o client key, preenchido com o valor atual;
- o client secret, sempre em branco: ele é gravado criptografado com a `APP_KEY` e nunca volta para o navegador. Deixe
  em branco para manter o atual.

Sem credenciais, a ação **Conectar TikTok** fica desabilitada. Trocar o client key (outro app) marca a conexão para
reconectar, porque os tokens pertencem ao app anterior; trocar só o client secret mantém a conexão.

O client secret e os tokens são criptografados com a `APP_KEY`. Se ela mudar, configure a chave antiga em
`APP_PREVIOUS_KEYS` ou cadastre as credenciais e reconecte a conta de novo.

### Conectando a conta

No Admix, em **Vídeos do TikTok**, clique em **Conectar TikTok**, faça login com a conta do cliente e autorize. Ao
voltar, a conta fica conectada e o primeiro sync já roda.

A página mostra a conta, o último sync, o último erro e a validade da conexão. O TikTok exige que o cliente autorize de
novo quando o refresh token expira; o aviso aparece 14 dias antes, com a ação **Reconectar TikTok**. Os vídeos
continuam no site mesmo com a conexão vencida.

**Desconectar** revoga o acesso no TikTok e apaga a conta, os vídeos e as capas.

### Permissões

O formulário de Grupos ganha, na linha "Vídeos do TikTok", as permissões **conectar** (conectar, reconectar e
desconectar), **sincronizar** ("Sincronizar agora") e **configurar** ("Credenciais do app"). Ocultar um vídeo do site
exige a permissão **atualizar**.

### Sincronização

```bash
php artisan tiktok:sync
```

Agendado de hora em hora (minuto de `filament-admix.schedule.minutes`, `withoutOverlapping`), com saída em
`storage/logs/command-tiktok-sync-YYYY-MM-DD.log`.

- O banco espelha os `max_videos` vídeos públicos mais recentes: vídeos apagados, tornados privados ou empurrados para
  fora do limite saem do site junto com a capa.
- O que foi ocultado no painel continua oculto nos próximos syncs.
- Se o TikTok falhar, nada é alterado, o erro aparece no painel e o comando termina com falha.

### Frontend

```php
use Agenciafmd\Tiktok\Models\TiktokVideo;

$videos = TiktokVideo::query()
    ->isActive()
    ->sort()
    ->limit(6)
    ->get();
```

| Atributo | Conteúdo |
|---|---|
| `cover_url` | URL pública da capa armazenada (pode ser `null` se o download falhou) |
| `display_title` | Título, ou o início da descrição quando não há título |
| `share_url` | Link do vídeo no TikTok |
| `embed_link` | Player de embed do TikTok (carrega cookies de terceiros: só use após o consentimento) |
| `published_at`, `view_count`, `like_count`, `comment_count`, `share_count`, `duration`, `width`, `height` | Dados do vídeo |

O link "Siga no TikTok" pode usar `TiktokService::make()->account()?->username`.

O pacote entrega só os dados: o markup fica no frontend de cada site. O `filament-starter` tem um carrossel pronto, com
o player do TikTok em modal, no componente `<x-frontend::sliders.tiktok :$videos />`.

### Dados de exemplo

```bash
php artisan db:seed --class="Agenciafmd\Tiktok\Database\Seeders\TiktokVideoSeeder"
```

Cria 12 vídeos fictícios com capas verticais, sem conta conectada.

## Desenvolvimento

Para alterar o pacote de dentro de um projeto (como o `filament-starter`), clone o repositório em
`packages/agenciafmd/laravel-tiktok`:

```bash
git clone git@github.com:agenciafmd/laravel-tiktok.git packages/agenciafmd/laravel-tiktok
```

E aponte o `composer.json` do projeto para o clone, no lugar da versão do Packagist:

```json
"repositories": {
    "agenciafmd/laravel-tiktok": {
        "type": "path",
        "url": "packages/agenciafmd/laravel-tiktok",
        "options": {
            "symlink": true
        }
    }
}
```

```bash
composer update agenciafmd/laravel-tiktok
```

Não faça commit desse repositório `path` no projeto: em outra máquina, sem o clone, o `composer install` falha.

## Testes

Os testes ficam em `tests/` e usam o `Tests\TestCase`, o Pest e o banco de testes da aplicação, então rodam de dentro
do projeto, com o clone em `packages/agenciafmd/laravel-tiktok`:

```bash
vendor/bin/pest packages/agenciafmd/laravel-tiktok/tests
```

## Licença

Este pacote é software livre e está disponível nos termos da licença MIT.
