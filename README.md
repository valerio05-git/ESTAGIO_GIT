# Plugins Moodle desenvolvidos no estagio

Este repositorio contem os plugins Moodle preparados para teste individual no Moodle da universidade.

## Estrutura

```text
plugins-inteiros/
  ai_manager/        -> plugin completo; copiar para moodle/local/ai_manager
  ai_chat/           -> plugin completo; copiar para moodle/blocks/ai_chat
  ai_difficulties/   -> plugin completo; copiar para moodle/blocks/ai_difficulties
  attendance/        -> plugin completo; copiar para moodle/mod/attendance

zips/
  ai_manager.zip
  ai_chat.zip
  ai_difficulties.zip
  attendance.zip
```

As pastas em `plugins-inteiros/` sao os plugins inteiros. Estao prontas para copiar diretamente para a instalacao Moodle.

## O que foi desenvolvido

### local_ai_manager

Plugin local que centraliza a configuracao e execucao de pedidos a ferramentas de IA. Neste trabalho e usado com o conector Ollama, permitindo que o Moodle envie prompts para um modelo local sem depender de APIs comerciais externas.

### block_ai_chat

Bloco de chat com IA integrado no Moodle. Foi adaptado para usar RAG sobre recursos da disciplina, especialmente PDFs. Quando o aluno faz uma pergunta, o plugin procura excertos relevantes nos materiais da disciplina, acrescenta esse contexto ao prompt enviado ao modelo e pede que a resposta indique a fonte usada.

### block_ai_difficulties

Bloco criado para professores. Analisa as perguntas feitas pelos alunos no AI Chat e mostra:

- numero de perguntas recentes;
- numero de alunos envolvidos;
- topicos mais perguntados;
- exemplos de perguntas;
- resumo automatico por IA com a parte da materia onde os alunos parecem ter mais dificuldades e uma sugestao pratica para o professor.

### mod_attendance

Plugin de assiduidade. Incluido separadamente para permitir testar a versao usada durante o estagio.

## Requisitos

- Moodle com permissao de administrador.
- PHP e extensoes exigidas pela versao do Moodle instalada.
- Base de dados configurada para o Moodle.
- Ollama instalado no servidor ou numa maquina acessivel pelo servidor Moodle.
- Modelo local descarregado no Ollama, por exemplo `llama3`.
- Utilitario `pdftotext` instalado no servidor Moodle para extracao de texto de PDFs.

Em Ubuntu/Debian, o `pdftotext` pode ser instalado com:

```bash
sudo apt install poppler-utils
```

## Instalacao dos plugins

1. Copiar cada pasta para o local correto dentro da instalacao Moodle:

```bash
cp -a plugins-inteiros/ai_manager /caminho/para/moodle/local/ai_manager
cp -a plugins-inteiros/ai_chat /caminho/para/moodle/blocks/ai_chat
cp -a plugins-inteiros/ai_difficulties /caminho/para/moodle/blocks/ai_difficulties
cp -a plugins-inteiros/attendance /caminho/para/moodle/mod/attendance
```

2. Entrar no Moodle como administrador.

3. Aceder a:

```text
Site administration > Notifications
```

4. Confirmar a atualizacao da base de dados quando o Moodle detetar os plugins.

Em alternativa, por linha de comandos:

```bash
php admin/cli/upgrade.php
php admin/cli/purge_caches.php
```

## Configuracao do Ollama

1. Instalar o Ollama:

```bash
curl -fsSL https://ollama.com/install.sh | sh
```

2. Descarregar o modelo:

```bash
ollama pull llama3
```

3. Confirmar que o Ollama esta a responder:

```bash
ollama list
curl http://127.0.0.1:11434/api/tags
```

4. Se o Moodle estiver num container Docker e o Ollama estiver no computador anfitriao, o endpoint normalmente nao deve ser `127.0.0.1`, porque dentro do container isso aponta para o proprio container. Nestes casos usar um endereco acessivel pelo container, por exemplo:

```text
http://host.docker.internal:11434/api/chat
```

Em Linux, se `host.docker.internal` nao estiver disponivel, pode ser necessario adicionar essa resolucao ao Docker ou usar o IP da maquina anfitria na rede Docker.

5. Se o Moodle e o Ollama estiverem no mesmo sistema, sem Docker, usar:

```text
http://127.0.0.1:11434/api/chat
```

## Configuracao no Moodle

1. Ir a:

```text
Site administration > AI tools administration
```

2. Adicionar/configurar uma ferramenta de IA do tipo `Ollama`.

3. Preencher:

- endpoint: `http://127.0.0.1:11434/api/chat` ou o endpoint acessivel pelo servidor Moodle;
- modelo: `llama3`;
- temperatura: valor baixo/moderado, por exemplo `0.2` ou `0.3`;
- timeout: aumentar se o servidor for lento, por exemplo `120` segundos.

4. Associar o Ollama ao proposito `chat`, porque tanto o AI Chat como o resumo do professor usam esse proposito.

5. Confirmar que as permissoes do `local_ai_manager` permitem aos alunos usar o chat e ao professor/admin visualizar os blocos.

## Como testar o AI Chat com RAG

1. Entrar numa disciplina Moodle.

2. Ativar o modo de edicao.

3. Adicionar o bloco `AI Chat`.

4. Adicionar um PDF como recurso da disciplina.

5. Fazer uma pergunta relacionada com o conteudo do PDF.

6. A resposta esperada deve usar informacao dos slides/documento e terminar com uma indicacao de fonte, por exemplo:

```text
Fonte: nome_do_ficheiro.pdf
```

Na primeira pergunta apos adicionar ou alterar PDFs, o plugin pode demorar mais porque precisa de indexar os documentos da disciplina.

## Como testar o bloco de dificuldades dos alunos

1. Adicionar o bloco `Dificuldades dos alunos` numa disciplina.

2. Entrar como aluno e fazer algumas perguntas no AI Chat.

3. Entrar como professor/admin na disciplina.

4. Verificar o bloco `Dificuldades dos alunos`.

5. Clicar em `Gerar/atualizar resumo` para pedir ao Ollama um resumo pedagogico das dificuldades.

O bloco usa apenas as perguntas feitas pelos alunos no AI Chat, ignora utilizadores com permissoes de professor/admin e considera por defeito os ultimos 30 dias.

## Notas importantes

- O AI Chat depende do `local_ai_manager`.
- O bloco `Dificuldades dos alunos` depende do `local_ai_manager` e dos logs gerados pelo `block_ai_chat`.
- Para PDFs, o servidor Moodle precisa de conseguir executar `pdftotext`.
- Modelos locais como `llama3` podem ser lentos em computadores com poucos recursos. Para testes mais rapidos, pode ser usado um modelo mais leve, como `tinyllama`, desde que esteja configurado no Ollama e no Moodle.
- Depois de copiar ou atualizar plugins, limpar caches do Moodle ajuda a evitar problemas de ficheiros antigos.

## Ordem recomendada para testar

1. Instalar `local_ai_manager`.
2. Configurar Ollama no Moodle.
3. Instalar e adicionar `block_ai_chat` numa disciplina.
4. Adicionar um PDF e testar uma pergunta sobre esse PDF.
5. Instalar e adicionar `block_ai_difficulties`.
6. Fazer perguntas como aluno e gerar o resumo como professor.
