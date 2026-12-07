# Finanças de Casa

Intranet para controle financeiro doméstico e de investimentos de um lar.

Stack: PHP 8.5 · Laravel 13 · Filament 5 · PostgreSQL 18, tudo em Docker.

## Subir o ambiente

Pré-requisito: Docker com Compose. Não é preciso PHP nem Composer na máquina.

```bash
cp .env.example .env              # ajuste senhas; HOST_UID/HOST_GID = saída de `id -u` / `id -g`
docker compose build
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
```

Acesse `http://localhost:8000` (porta em `APP_PORT`). Na rede de casa, use o IP da máquina.

### Acesso pela rede de casa

Com o Docker Desktop, a porta `APP_PORT` fica aberta em todas as interfaces do Windows: outros aparelhos da rede
acessam `http://IP-DA-MÁQUINA:8000` (veja o IP com `ipconfig`, adaptador Ethernet/Wi-Fi).

- No `.env`, deixe `APP_URL` com esse endereço e, em uso real, `APP_ENV=production` e `APP_DEBUG=false`
  (com debug ligado, qualquer erro mostra detalhes internos para quem estiver na rede). Depois:
  `docker compose exec app php artisan config:clear && docker compose restart app queue scheduler`.
- Reserve o IP da máquina no roteador (DHCP fixo); se ele mudar, o link muda junto.
- Se outro aparelho não abrir, libere a porta no Firewall do Windows (PowerShell como administrador):
  `New-NetFirewallRule -DisplayName "Financas de Casa 8000" -Direction Inbound -Protocol TCP -LocalPort 8000 -Action Allow -Profile Private,Public`.
- O Google Drive continua sendo conectado pelo próprio computador, em `localhost` (o Google não aceita IP da rede como retorno).
- Cada pessoa precisa de usuário próprio (não há cadastro público): `app:add-member` para entrar no mesmo lar,
  ou `app:create-household` para um lar separado, com dados isolados.

Serviços do `compose.yaml`:

| Serviço     | Função                                                   |
| ----------- | -------------------------------------------------------- |
| `app`       | PHP-FPM com a aplicação                                   |
| `web`       | nginx, publica a porta `APP_PORT`                         |
| `db`        | PostgreSQL 18 (volume `db-data`; cria também o banco `testing`) |
| `queue`     | `php artisan queue:work` (fila `database`)                |
| `scheduler` | `php artisan schedule:work`                              |
| `backup`    | `pg_dump` diário (ver [Backup](#backup))                  |

### Instalar como app (PWA)

O sistema pode ser instalado como aplicativo no Chrome ou no Edge, no Windows e no Linux: abre em janela própria,
com ícone no menu Iniciar/lançador e sem a barra do navegador.

1. Abra `http://localhost:8000` ou `http://127.0.0.1:8000` **no próprio computador que roda o Docker**.
2. Clique no ícone de instalar na barra de endereço (monitor com seta) ou no botão **Instalar app** (seta para baixo)
   na barra superior do sistema, ao lado do olho do modo privacidade. Chrome: menu ⋮ → *Transmitir, salvar e
   compartilhar* → *Instalar página como app*. Edge: menu … → *Aplicativos* → *Instalar este site como aplicativo*.
3. Para desinstalar: na janela do app, menu ⋮ → *Desinstalar Finanças de Casa*.

O navegador só oferece a instalação em endereço seguro: `localhost`, `127.0.0.1` ou `https://`. Pelo IP da rede
(`http://192.168…`) o sistema funciona, mas não aparece a opção de instalar; isso exigiria HTTPS na rede (por
exemplo, certificado local com `mkcert`), que ainda não foi feito.

O service worker (`public/sw.js`) não guarda páginas nem dados financeiros: tudo vem sempre do servidor. Só a página
"Sem conexão" (`public/offline.html`) fica no cache, para aparecer quando o Docker estiver parado. Os ícones ficam em
`public/icons/` (os PNGs foram gerados a partir dos SVGs).

## Criar o lar e os usuários

Não há registro público. Crie o lar (com o primeiro usuário, administrador) e depois os demais membros:

```bash
docker compose exec app php artisan app:create-household
docker compose exec app php artisan app:add-member
```

No primeiro login cada usuário é obrigado a configurar o 2FA com um app autenticador
(Google Authenticator, 1Password, etc.) e recebe códigos de recuperação.

### Dados de demonstração

```bash
docker compose exec app php artisan migrate:fresh --seed
```

Cria o lar "Casa Demo" com `eduardo@demo.local` e `maria@demo.local` (senha `password`),
contas pessoais e compartilhadas e 3 meses de lançamentos. Não roda em produção.

## Google Drive (comprovantes e cópia do backup)

Os comprovantes dos lançamentos ficam no Google Drive do lar. O app usa o escopo `drive.file`:
só enxerga os arquivos e pastas que ele mesmo cria (nada do resto do seu Drive).

1. No [Google Cloud Console](https://console.cloud.google.com/), crie um projeto e ative a **Google Drive API**
   (APIs e serviços → Biblioteca).
2. Em **Tela de permissão OAuth**, escolha "Externo", preencha nome e e-mail e adicione os escopos
   `.../auth/drive.file`, `openid` e `email`. Depois **publique o app ("Em produção")**: em "Teste" o Google
   expira a conexão a cada 7 dias. Com esses escopos não é preciso verificação.
3. Em **Credenciais → Criar credenciais → ID do cliente OAuth → Aplicativo da Web**, adicione o URI de
   redirecionamento `http://localhost:8000/google/callback`.
4. Coloque o ID e a chave no `.env` (`GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`) e rode
   `docker compose exec app php artisan config:clear`.
5. **No próprio computador** (endereço `localhost`; o Google não aceita o IP da rede de casa como retorno),
   entre como administrador do lar, abra **Configurações → Google Drive** e clique em **Conectar Google Drive**.
   Depois de conectado, os comprovantes funcionam de qualquer aparelho da rede.

Os arquivos ficam em `Finanças de Casa/ano/mês` (a pasta raiz pode ser renomeada na mesma tela) e são abertos
sempre pelo app, que confere quem pode ver cada um. Todo dia às 04:00 o backup mais recente de `./backups`
também é copiado para `Finanças de Casa/Backups` (mantidos 30 dias). Com mais de um lar, defina
`GOOGLE_BACKUP_HOUSEHOLD_ID`, já que o dump contém o banco inteiro.

Para desenvolver sem conta Google, use `ATTACHMENTS_DISK=local` no `.env`.

### Lançar fora de casa (Google Forms)

Com o servidor desligado ou fora da rede de casa, os lançamentos vão por um formulário do Google Forms.
As respostas caem numa planilha, e o servidor as importa quando estiver ligado e apaga da planilha as linhas importadas.

Configuração (uma vez, com o Google Drive já conectado):

1. No Google Cloud Console, no mesmo projeto, ative também a **Google Forms API** e a **Google Sheets API**.
   O escopo continua `drive.file`: formulário e planilha são criados pelo próprio app.
2. Rode `docker compose exec app php artisan app:offline-form:setup`. O comando mostra o link para responder
   (guarde no celular), o link de edição do formulário e o da planilha.
3. No formulário (link de edição) → **Respostas** → **Vincular ao Planilhas** → **Selecionar planilha existente**
   → escolha "Finanças de Casa — lançamentos (respostas)". O Google não deixa fazer esse vínculo por código.

Uso:

- O formulário exige login no Google e registra o e-mail. Só são aceitas respostas de e-mails de membros do lar
  (ou da conta Google conectada, que vale por quem a conectou); quem respondeu fica como "pago por".
- Conta e Categoria são listas, atualizadas a cada sincronização (contas ativas que quem conectou o Google vê).
  Despesa ou receita vem da categoria; o valor é sem sinal. Com **Parcelas** (2 a 72, só cartão) vira compra parcelada,
  com o valor total.
- `app:sync-offline-entries` roda de hora em hora pelo scheduler (ou na mão). Linhas com problema ficam na planilha
  e o motivo aparece na aba **Erros**: corrija a linha na planilha (ou apague e responda de novo).
- Uma resposta já importada não é lançada de novo, mesmo se a linha não tiver sido apagada.
- `app:offline-form:setup --replace` cria outro formulário no lugar do atual.

## Investimentos (cotações e CDI)

- **Cotações da B3:** crie um token gratuito em [brapi.dev](https://brapi.dev) e coloque em `BRAPI_TOKEN` no `.env`.
  As cotações são buscadas nos dias úteis às 19:00 (ou pelo botão "Atualizar cotações" na Carteira, ou
  `docker compose exec app php artisan app:fetch-quotes`). Sem cotação, o app usa a última disponível e avisa.
- **Ativos do exterior:** crie uma chave gratuita em [finnhub.io](https://finnhub.io) e coloque em
  `FINNHUB_TOKEN` no `.env` (ações e ETFs dos EUA). A conta da corretora precisa estar na moeda do ativo (ex.: USD).
- **Câmbio (PTAX do Banco Central, sem token):** atualizado nos dias úteis às 13:30 para as moedas usadas nas
  contas. Na primeira vez, carregue o histórico desde a primeira compra no exterior:

  ```bash
  docker compose exec app php artisan app:fetch-exchange-rates --from=2020-01-01
  ```

- **CDI (Banco Central, sem token):** atualizado todo dia às 09:00 com os últimos 30 dias. Na primeira vez,
  carregue o histórico desde o início dos seus investimentos:

  ```bash
  docker compose exec app php artisan app:fetch-cdi --from=2020-01-01
  ```

## Financiamentos (TR, seguros e encargos)

Em **Patrimônio → Dívidas**, o financiamento pode ser cadastrado com a taxa **ao mês** ou **ao ano** (efetiva ou
nominal; o app converte). Use a taxa efetiva de juros do contrato, não o CET. Para financiamento imobiliário:

- **Saldo corrigido pela TR:** em cada vencimento, o saldo é corrigido pela TR do período (série 226 do Banco Central,
  sem token), atualizada todo dia às 09:10; as parcelas ainda não pagas são recalculadas. Na primeira vez:
  `docker compose exec app php artisan app:fetch-tr --from=2026-01-01`.
- **Seguro sobre o saldo (MIP)** em % ao mês e **encargos fixos** (seguro do imóvel, taxa de administração) entram
  no valor de cada parcela, que passa a bater com o débito do banco.
- Contrato antigo: cadastre a partir de hoje, com o **saldo devedor atual**, o **prazo restante** e a **próxima parcela**.
  Se o saldo se afastar do banco, use **Ajustar saldo devedor** na tela da dívida.

## Importação de extratos

Em **Importações → Importar extrato**, envie OFX (recomendado), CSV (com perfil da conta) ou **PDF** do extrato
da conta ou da fatura do cartão. O PDF é lido com `pdftotext` (pacote `poppler-utils`, já na imagem do app;
depois de atualizar o código rode `docker compose build app && docker compose up -d`). PDF protegido: informe
a senha no mesmo formulário; ela só é usada para ler o arquivo e não é guardada.

Os leitores são escolhidos pelo texto do PDF. Nubank (conta e fatura), Bradesco (conta e fatura), Itaú (fatura), PicPay e Mercado Pago foram conferidos com PDFs reais. Há também um leitor genérico para os demais bancos. A tela de revisão mostra qual leitor foi usado; se algum
lançamento vier errado, guarde o PDF (fora do git) para ajustarmos o leitor.

## E-mail (enviar resumos)

A tela **Enviar por e-mail** manda o resumo do mês, o patrimônio e/ou a carteira para pessoas do lar ou qualquer outro e-mail.
Por padrão vai só o que é compartilhado do lar; a opção "Minha visão completa" inclui as suas contas pessoais.
Os números são calculados na hora do envio, e o container `queue` entrega as mensagens.

Enquanto `MAIL_MAILER=log`, nada sai: as mensagens ficam em `storage/logs/laravel.log`. Para enviar pelo Gmail:

1. Ative a verificação em 2 etapas da conta Google que vai enviar.
2. Em <https://myaccount.google.com/apppasswords>, crie uma senha de app (nome: "Finanças de Casa"). O Google mostra 16 letras.
3. No `.env`:
   ```
   MAIL_MAILER=smtp
   MAIL_HOST=smtp.gmail.com
   MAIL_PORT=587
   MAIL_USERNAME=sua.conta@gmail.com
   MAIL_PASSWORD="abcd efgh ijkl mnop"
   MAIL_FROM_ADDRESS=sua.conta@gmail.com
   ```
   O remetente precisa ser a própria conta (ou um alias dela).
4. Aplique: `docker compose exec app php artisan config:clear` e `docker compose restart queue`.

Se um envio falhar (senha errada, por exemplo), o job aparece em `docker compose exec app php artisan queue:failed`; corrija o `.env` e rode `queue:retry all`.

## Testes e qualidade

```bash
docker compose exec app composer test               # Pest, no banco `testing` do Postgres
docker compose exec app vendor/bin/pint --test      # estilo
docker compose exec app vendor/bin/phpstan analyse  # Larastan nível 6
```

## Backup

O container `backup` faz um `pg_dump` em formato custom (já compactado) todos os dias às
`BACKUP_AT` (padrão 03:00) e grava em `BACKUP_PATH` (padrão `./backups`, fora do git).
Arquivos com mais de `BACKUP_RETENTION_DAYS` (padrão 30) dias são apagados.

```bash
docker compose logs backup            # histórico dos backups
docker compose run --rm backup now    # backup imediato
```

> A pasta `./backups` fica na mesma máquina do banco. Copie-a periodicamente para outro lugar
> (HD externo, nuvem) até a entrega que envia o backup ao Google Drive.

### Restaurar um backup

1. Escolha o arquivo em `./backups` (ex.: `household_finances_2026-09-28_0300.dump`).
2. Pare quem escreve no banco:

   ```bash
   docker compose stop web app queue scheduler
   ```

3. Recrie o banco e restaure (troque usuário/banco se mudou no `.env`):

   ```bash
   docker compose exec db dropdb -U household household_finances
   docker compose exec db createdb -U household household_finances
   docker compose exec -T db pg_restore -U household -d household_finances --no-owner \
       < backups/household_finances_2026-09-28_0300.dump
   ```

4. Suba de novo e confira:

   ```bash
   docker compose start app web queue scheduler
   docker compose exec db psql -U household -d household_finances \
       -c "select count(*) from transactions;"
   ```

Para só conferir um backup sem mexer no banco principal, restaure num banco à parte
(`createdb restore_check`, `pg_restore -d restore_check ...`) e apague-o depois.

**Teste de restauração realizado em 28/09/2026:** backup do banco com os dados de demonstração
restaurado no banco `restore_check`. Contagens de lares (1), usuários (2), contas (5),
categorias (42) e lançamentos (39), e a soma dos valores dos lançamentos, idênticas às do original.
