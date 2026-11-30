<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$origem = $_SERVER['HTTP_ORIGIN'] ?? '';
$origensPermitidas = array_filter(
    array_map(
        'trim',
        explode(
            ',',
            getenv('OCTOSABER_ALLOWED_ORIGINS')
                ?: 'http://localhost:8081,http://127.0.0.1:8081,http://192.168.200.27:8081,https://octosaber-mobile.onrender.com'
        )
    )
);

header('Vary: Origin');

if (in_array($origem, $origensPermitidas, true)) {
    header('Access-Control-Allow-Origin: ' . $origem);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$isHttps =
    (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => $isHttps ? 'None' : 'Lax'
]);

session_start();

/*
============================================================
 OctorSaber
 API PHP + PostgreSQL
============================================================
*/

/*
============================================================
 CONFIGURAÇÃO DO BANCO
============================================================
*/

const MSG_LOGIN_INVALIDO = 'Não foi possível fazer login. Confira seus dados e tente novamente.';

/*
============================================================
 CONEXÃO COM O BANCO
============================================================
*/

function conectarBanco(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databaseUrl = getenv('DATABASE_URL');
    if ($databaseUrl === false || trim($databaseUrl) === '') {
        error_log('DATABASE_URL is not configured.');
        responder(
            [
                'ok' => false,
                'erro' => 'A configuração do banco de dados não foi definida.'
            ],
            500
        );
    }

    $parts = parse_url($databaseUrl);
    if ($parts === false) {
        error_log('DATABASE_URL is invalid.');
        responder(
            [
                'ok' => false,
                'erro' => 'A configuração do banco de dados é inválida.'
            ],
            500
        );
    }

    $scheme = $parts['scheme'] ?? '';
    $host = $parts['host'] ?? '';
    $database = rawurldecode(ltrim($parts['path'] ?? '', '/'));
    $port = $parts['port'] ?? 5432;
    $user = rawurldecode($parts['user'] ?? '');
    $password = rawurldecode($parts['pass'] ?? '');

    if (
        !in_array($scheme, ['postgres', 'postgresql'], true) ||
        $host === '' ||
        $database === '' ||
        $user === '' ||
        str_contains($host, ';') ||
        str_contains($database, ';') ||
        $port < 1 ||
        $port > 65535
    ) {
        error_log('DATABASE_URL is invalid.');
        responder(
            [
                'ok' => false,
                'erro' => 'A configuração do banco de dados é inválida.'
            ],
            500
        );
    }

    $options = [];
    parse_str($parts['query'] ?? '', $options);
    $sslMode = $options['sslmode'] ?? 'prefer';
    if (!in_array($sslMode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
        error_log('DATABASE_URL has an invalid sslmode.');
        responder(
            [
                'ok' => false,
                'erro' => 'A configuração do banco de dados é inválida.'
            ],
            500
        );
    }

    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
        $host,
        $port,
        $database,
        $sslMode
    );

    try {
        $pdo = new PDO(
            $dsn,
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );

        return $pdo;
    } catch (PDOException $e) {
        error_log('PostgreSQL connection failed: ' . $e->getMessage());
        responder(
            [
                'ok' => false,
                'erro' => 'Não foi possível conectar ao banco de dados.'
            ],
            500
        );
    }
}

/*
============================================================
 RESPOSTA JSON
============================================================
*/

function responder(array $dados, int $status = 200): never
{
    http_response_code($status);

    echo json_encode(
        $dados,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

/*
============================================================
 DADOS RECEBIDOS
============================================================
*/

function receberDados(): array
{
    $conteudo = file_get_contents('php://input');

    if (!$conteudo) {
        return $_POST ?: [];
    }

    $json = json_decode($conteudo, true);

    if (is_array($json)) {
        return $json;
    }

    return $_POST ?: [];
}

/*
============================================================
 USUÁRIO LOGADO
============================================================
*/

function usuarioAtual(): ?int
{
    if (isset($_SESSION['id_usuario'])) {
        return (int) $_SESSION['id_usuario'];
    }

    return null;
}

function exigirLogin(): int
{
    $id = usuarioAtual();

    if (!$id) {

        responder(
            [
                'ok' => false,
                'erro' => 'Usuário não autenticado.'
            ],
            401
        );
    }

    return $id;
}

function recalcularProgressoCurso(PDO $pdo, int $idUsuario, int $idCurso): array
{
    $stmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total,
            SUM(
                CASE
                    WHEN pa.id_aula IS NULL THEN 0
                    ELSE 1
                END
            ) AS concluidas
         FROM aulas a
         LEFT JOIN progresso_aulas pa
            ON pa.id_aula = a.id_aula
           AND pa.id_usuario = ?
         WHERE a.id_curso = ?
           AND a.ativo = 1"
    );
    $stmt->execute([$idUsuario, $idCurso]);
    $contagem = $stmt->fetch();

    $total = (int) $contagem['total'];
    $concluidas = (int) $contagem['concluidas'];
    $percentual = $total > 0
        ? round(($concluidas / $total) * 100, 2)
        : 0;
    $status = $percentual >= 100 ? 'CONCLUIDO' : 'ATIVO';

    $stmt = $pdo->prepare(
        "UPDATE matriculas_cursos
         SET percentual_conclusao = ?,
             status = ?,
             data_conclusao = CASE
                 WHEN ? = 'CONCLUIDO' THEN COALESCE(data_conclusao, CURRENT_TIMESTAMP)
                 ELSE NULL
             END
         WHERE id_usuario = ?
           AND id_curso = ?"
    );
    $stmt->execute(
        [$percentual, $status, $status, $idUsuario, $idCurso]
    );

    return [
        'percentual_conclusao' => $percentual,
        'status' => $status
    ];
}

function calcularNivelPorXp(int $xp): int
{
    return $xp <= 10
        ? 1
        : (int) floor(($xp - 1) / 10) + 1;
}

function senhaValida(PDO $pdo, array $usuario, string $senha): bool
{
    $senhaArmazenada = (string) ($usuario['senha_hash'] ?? '');

    if ($senha === '' || $senhaArmazenada === '') {
        return false;
    }

    $informacoesHash = password_get_info($senhaArmazenada);

    if (($informacoesHash['algo'] ?? null) !== null) {
        return password_verify($senha, $senhaArmazenada);
    }

    if (!hash_equals($senhaArmazenada, $senha)) {
        return false;
    }

    $stmt = $pdo->prepare(
        'UPDATE usuarios
         SET senha_hash = ?
         WHERE id_usuario = ?
           AND senha_hash = ?'
    );

    $stmt->execute(
        [
            password_hash($senha, PASSWORD_DEFAULT),
            $usuario['id_usuario'],
            $senhaArmazenada
        ]
    );

    return $stmt->rowCount() === 1;
}

/*
============================================================
 INICIALIZAÇÃO
============================================================
*/

$pdo = conectarBanco();

$dados = receberDados();

$acao =
    $_GET['action']
    ?? $_POST['action']
    ?? '';

/*
============================================================
 ROTAS
============================================================
*/

try {

    switch ($acao) {

        /*
        ========================================================
        TESTE DA API
        ========================================================
        */

        case 'status':

            responder(
                [
                    'ok' => true,
                    'sistema' => 'OctorSaber',
                    'api' => 'online',
                    'banco' => 'PostgreSQL',
                    'php' => PHP_VERSION,
                    'autenticado' => usuarioAtual() !== null
                ]
            );

            break;


        /*
        ========================================================
        LOGIN POR RA
        ========================================================
        */

        case 'login_ra':

            $ra =
                trim(
                    (string)
                    ($dados['ra'] ?? '')
                );

            $senha =
                (string)
                ($dados['senha'] ?? '');

            if ($ra === '') {

                responder(
                    [
                        'ok' => false,
                        'erro' => MSG_LOGIN_INVALIDO
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "SELECT
                    u.id_usuario,
                    u.id_perfil,
                    u.nome,
                    u.email,
                    u.ra,
                    u.senha_hash,
                    u.tipo_acesso,
                    u.objetivo,
                    u.nivel,
                    u.status,
                    p.nome AS perfil
                FROM usuarios u
                INNER JOIN perfis p
                    ON p.id_perfil = u.id_perfil
                WHERE LOWER(u.ra) = LOWER(?)
                LIMIT 1"
            );

            $stmt->execute([$ra]);

            $usuario = $stmt->fetch();

            if (!$usuario) {

                responder(
                    [
                        'ok' => false,
                        'erro' => MSG_LOGIN_INVALIDO
                    ],
                    401
                );
            }

            if ($usuario['status'] !== 'ATIVO' || !senhaValida($pdo, $usuario, $senha)) {

                responder(
                    [
                        'ok' => false,
                        'erro' => MSG_LOGIN_INVALIDO
                    ],
                    401
                );
            }

            session_regenerate_id(true);

            $_SESSION['id_usuario'] =
                (int)
                $usuario['id_usuario'];

            $stmt = $pdo->prepare(
                "UPDATE usuarios
                 SET ultimo_login = CURRENT_TIMESTAMP
                 WHERE id_usuario = ?"
            );

            $stmt->execute(
                [
                    $usuario['id_usuario']
                ]
            );

            unset($usuario['senha_hash']);

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Login realizado com sucesso.',
                    'usuario' => $usuario
                ]
            );

            break;


        /*
        ========================================================
        LOGIN POR E-MAIL
        ========================================================
        */

        case 'login_email':

            $email =
                trim(
                    (string)
                    ($dados['email'] ?? '')
                );

            $senha =
                (string)
                ($dados['senha'] ?? '');

            if ($email === '' || $senha === '') {

                responder(
                    [
                        'ok' => false,
                        'erro' => MSG_LOGIN_INVALIDO
                    ],
                    401
                );
            }

            $stmt = $pdo->prepare(
                "SELECT
                    u.id_usuario,
                    u.id_perfil,
                    u.nome,
                    u.email,
                    u.ra,
                    u.senha_hash,
                    u.tipo_acesso,
                    u.objetivo,
                    u.nivel,
                    u.status,
                    p.nome AS perfil
                FROM usuarios u
                INNER JOIN perfis p
                    ON p.id_perfil = u.id_perfil
                WHERE LOWER(u.email) = LOWER(?)
                LIMIT 1"
            );

            $stmt->execute([$email]);

            $usuario = $stmt->fetch();

            if (
                !$usuario ||
                $usuario['status'] !== 'ATIVO' ||
                !senhaValida($pdo, $usuario, $senha)
            ) {

                responder(
                    [
                        'ok' => false,
                        'erro' => MSG_LOGIN_INVALIDO
                    ],
                    401
                );
            }

            session_regenerate_id(true);

            $_SESSION['id_usuario'] =
                (int)
                $usuario['id_usuario'];

            $stmt = $pdo->prepare(
                "UPDATE usuarios
                 SET ultimo_login = CURRENT_TIMESTAMP
                 WHERE id_usuario = ?"
            );

            $stmt->execute(
                [
                    $usuario['id_usuario']
                ]
            );

            unset($usuario['senha_hash']);

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Login realizado com sucesso.',
                    'usuario' => $usuario
                ]
            );

            break;


        /*
        ========================================================
        LOGOUT
        ========================================================
        */

        case 'logout':

            $_SESSION = [];

            session_destroy();

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Sessão encerrada.'
                ]
            );

            break;


        /*
        ========================================================
        USUÁRIO ATUAL
        ========================================================
        */

        case 'me':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    u.id_usuario,
                    u.nome,
                    u.email,
                    u.ra,
                    u.tipo_acesso,
                    u.objetivo,
                    u.nivel,
                    u.status,
                    p.nome AS perfil
                FROM usuarios u
                INNER JOIN perfis p
                    ON p.id_perfil = u.id_perfil
                WHERE u.id_usuario = ?
                LIMIT 1"
            );

            $stmt->execute([$idUsuario]);

            $usuario = $stmt->fetch();

            if (!$usuario) {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'Usuário não encontrado.'
                    ],
                    404
                );
            }

            responder(
                [
                    'ok' => true,
                    'usuario' => $usuario
                ]
            );

            break;


        /*
        ========================================================
        CURSOS
        ========================================================
        */

        case 'cursos':

            exigirLogin();

            $stmt = $pdo->query(
                "SELECT
                    c.id_curso,
                    c.nome,
                    c.descricao,
                    c.nivel,
                    c.quantidade_aulas,
                    c.id_categoria,
                    cat.nome AS categoria
                FROM cursos c
                LEFT JOIN categorias cat
                    ON cat.id_categoria = c.id_categoria
                WHERE c.ativo = 1
                ORDER BY c.nome"
            );

            responder(
                [
                    'ok' => true,
                    'cursos' => $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        CURSO ESPECÍFICO
        ========================================================
        */

        case 'curso':

            $idUsuario = exigirLogin();

            $idCurso =
                (int)
                (
                    $dados['id_curso']
                    ?? $_GET['id_curso']
                    ?? 0
                );

            if ($idCurso <= 0) {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'Curso inválido.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "SELECT
                    c.id_curso,
                    c.nome,
                    c.descricao,
                    c.nivel,
                    c.quantidade_aulas,
                    cat.nome AS categoria
                FROM cursos c
                LEFT JOIN categorias cat
                    ON cat.id_categoria = c.id_categoria
                WHERE c.id_curso = ?
                  AND c.ativo = 1"
            );

            $stmt->execute([$idCurso]);

            $curso = $stmt->fetch();

            if (!$curso) {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'Curso não encontrado.'
                    ],
                    404
                );
            }

            $stmt = $pdo->prepare(
                "SELECT
                    a.id_aula,
                    a.titulo,
                    a.descricao,
                    a.numero_aula,
                    a.video_url,
                    a.material_url,
                    a.duracao_minutos,
                    CASE
                        WHEN pa.id_aula IS NULL THEN 0
                        ELSE 1
                    END AS concluida
                FROM aulas a
                LEFT JOIN progresso_aulas pa
                    ON pa.id_aula = a.id_aula
                   AND pa.id_usuario = ?
                WHERE a.id_curso = ?
                  AND a.ativo = 1
                ORDER BY a.numero_aula"
            );

            $stmt->execute([$idUsuario, $idCurso]);

            $curso['aulas'] =
                $stmt->fetchAll();

            responder(
                [
                    'ok' => true,
                    'curso' => $curso
                ]
            );

            break;


        /*
        ========================================================
        MATRÍCULA EM CURSO
        ========================================================
        */

        case 'matricular':

            $idUsuario = exigirLogin();

            $idCurso =
                (int)
                ($dados['id_curso'] ?? 0);

            if ($idCurso <= 0) {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'Curso inválido.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "INSERT INTO matriculas_cursos
                    (
                        id_usuario,
                        id_curso,
                        percentual_conclusao,
                        status
                    )
                 VALUES
                    (?, ?, 0, 'ATIVO')"
            );

            try {

                $stmt->execute(
                    [
                        $idUsuario,
                        $idCurso
                    ]
                );

            } catch (PDOException $e) {

                if ($e->getCode() === '23000') {

                    responder(
                        [
                            'ok' => false,
                            'erro' => 'Usuário já está matriculado neste curso.'
                        ],
                        409
                    );
                }

                throw $e;
            }

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Matrícula realizada com sucesso.'
                ]
            );

            break;


        /*
        ========================================================
        PROGRESSO
        ========================================================
        */

        case 'progresso':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    m.id_matricula,
                    m.id_curso,
                    c.nome AS curso,
                    m.percentual_conclusao,
                    m.status,
                    m.data_matricula,
                    m.data_conclusao
                FROM matriculas_cursos m
                INNER JOIN cursos c
                    ON c.id_curso = m.id_curso
                WHERE m.id_usuario = ?
                ORDER BY m.data_matricula DESC"
            );

            $stmt->execute(
                [
                    $idUsuario
                ]
            );

            responder(
                [
                    'ok' => true,
                    'progresso' => $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        CONCLUIR AULA
        ========================================================
        */

        case 'concluir_aula':

            $idUsuario = exigirLogin();
            $idAula = (int)($dados['id_aula'] ?? 0);

            if ($idAula <= 0) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Aula inválida.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "SELECT id_curso
                 FROM aulas
                 WHERE id_aula = ?
                   AND ativo = 1
                 LIMIT 1"
            );
            $stmt->execute([$idAula]);
            $aula = $stmt->fetch();

            if (!$aula) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Aula não encontrada.'
                    ],
                    404
                );
            }

            $idCurso = (int)$aula['id_curso'];
            $stmt = $pdo->prepare(
                "SELECT id_matricula
                 FROM matriculas_cursos
                 WHERE id_usuario = ?
                   AND id_curso = ?
                   AND status IN ('ATIVO', 'CONCLUIDO')
                 LIMIT 1"
            );
            $stmt->execute([$idUsuario, $idCurso]);

            if (!$stmt->fetch()) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Matricule-se no curso para registrar o progresso.'
                    ],
                    403
                );
            }

            $pdo->beginTransaction();

            try {
                $stmt = $pdo->prepare(
                    "INSERT INTO progresso_aulas
                        (id_usuario, id_aula, concluida_em)
                     VALUES (?, ?, CURRENT_TIMESTAMP)
                     ON CONFLICT (id_usuario, id_aula)
                     DO UPDATE SET concluida_em = EXCLUDED.concluida_em"
                );
                $stmt->execute([$idUsuario, $idAula]);

                $progresso = recalcularProgressoCurso(
                    $pdo,
                    $idUsuario,
                    $idCurso
                );

                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                throw $e;
            }

            responder(
                [
                    'ok' => true,
                    'concluida' => true,
                    'percentual_conclusao' => $progresso['percentual_conclusao'],
                    'status' => $progresso['status']
                ]
            );

            break;

        case 'reabrir_aula':

            $idUsuario = exigirLogin();
            $idAula = (int) ($dados['id_aula'] ?? 0);

            if ($idAula <= 0) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Aula inválida.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "SELECT id_curso
                 FROM aulas
                 WHERE id_aula = ?
                   AND ativo = 1
                 LIMIT 1"
            );
            $stmt->execute([$idAula]);
            $aula = $stmt->fetch();

            if (!$aula) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Aula não encontrada.'
                    ],
                    404
                );
            }

            $idCurso = (int) $aula['id_curso'];
            $stmt = $pdo->prepare(
                "SELECT id_matricula
                 FROM matriculas_cursos
                 WHERE id_usuario = ?
                   AND id_curso = ?
                   AND status IN ('ATIVO', 'CONCLUIDO')
                 LIMIT 1"
            );
            $stmt->execute([$idUsuario, $idCurso]);

            if (!$stmt->fetch()) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Matricule-se no curso para alterar o progresso.'
                    ],
                    403
                );
            }

            $pdo->beginTransaction();

            try {
                $stmt = $pdo->prepare(
                    "DELETE FROM progresso_aulas
                     WHERE id_usuario = ?
                       AND id_aula = ?"
                );
                $stmt->execute([$idUsuario, $idAula]);

                $progresso = recalcularProgressoCurso(
                    $pdo,
                    $idUsuario,
                    $idCurso
                );

                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                throw $e;
            }

            responder(
                [
                    'ok' => true,
                    'concluida' => false,
                    'percentual_conclusao' => $progresso['percentual_conclusao'],
                    'status' => $progresso['status']
                ]
            );

            break;


        /*
        ========================================================
        QUESTÕES
        ========================================================
        */

        case 'disciplinas':

            exigirLogin();

            $stmt = $pdo->query(
                "SELECT
                    d.id_disciplina,
                    d.nome,
                    COUNT(q.id_questao) AS quantidade_questoes
                FROM disciplinas d
                INNER JOIN questoes q
                    ON q.id_disciplina = d.id_disciplina
                   AND q.ativo = 1
                GROUP BY d.id_disciplina, d.nome
                ORDER BY d.nome"
            );

            responder(
                [
                    'ok' => true,
                    'disciplinas' => $stmt->fetchAll()
                ]
            );

            break;

        case 'questoes':

            $idUsuario = exigirLogin();

            $limite =
                min(
                    100,
                    max(
                        1,
                        (int)
                        (
                            $dados['limite']
                            ?? $_GET['limite']
                            ?? 20
                        )
                    )
                );

            $idDisciplina =
                (int)
                (
                    $dados['id_disciplina']
                    ?? $_GET['id_disciplina']
                    ?? 0
                );

            $idBanca =
                (int)
                (
                    $dados['id_banca']
                    ?? $_GET['id_banca']
                    ?? 0
                );

            $sql =
                "SELECT
                    q.id_questao,
                    q.enunciado,
                    q.dificuldade,
                    q.explicacao,
                    q.xp,
                    q.id_disciplina,
                    d.nome AS disciplina,
                    q.id_banca,
                    b.nome AS banca
                FROM questoes q
                LEFT JOIN disciplinas d
                    ON d.id_disciplina = q.id_disciplina
                LEFT JOIN bancas b
                    ON b.id_banca = q.id_banca
                WHERE q.ativo = 1";

            $parametros = [];

            if ($idDisciplina > 0) {

                $sql .=
                    " AND q.id_disciplina = ?";

                $parametros[] =
                    $idDisciplina;
            }

            if ($idBanca > 0) {

                $sql .=
                    " AND q.id_banca = ?";

                $parametros[] =
                    $idBanca;
            }

            $naoRespondidas = filter_var(
                $dados['nao_respondidas']
                    ?? $_GET['nao_respondidas']
                    ?? false,
                FILTER_VALIDATE_BOOLEAN
            );

            if ($naoRespondidas) {
                $sql .=
                    " AND NOT EXISTS (
                        SELECT 1
                        FROM respostas_questoes r
                        WHERE r.id_usuario = ?
                          AND r.id_questao = q.id_questao
                    )";

                $parametros[] = $idUsuario;
            }

            $comAlternativas = filter_var(
                $dados['com_alternativas']
                    ?? $_GET['com_alternativas']
                    ?? false,
                FILTER_VALIDATE_BOOLEAN
            );

            if ($comAlternativas) {
                $sql .=
                    " AND (
                        SELECT COUNT(*)
                        FROM alternativas a
                        WHERE a.id_questao = q.id_questao
                    ) >= 2";
            }

            $sql .=
                " ORDER BY RANDOM()
                  LIMIT " . $limite;

            $stmt =
                $pdo->prepare($sql);

            $stmt->execute(
                $parametros
            );

            $questoes =
                $stmt->fetchAll();

            foreach ($questoes as &$questao) {

                $stmtAlternativas =
                    $pdo->prepare(
                        "SELECT
                            id_alternativa,
                            letra,
                            texto
                        FROM alternativas
                        WHERE id_questao = ?
                        ORDER BY letra"
                    );

                $stmtAlternativas->execute(
                    [
                        $questao['id_questao']
                    ]
                );

                $questao['alternativas'] =
                    $stmtAlternativas->fetchAll();
            }

            responder(
                [
                    'ok' => true,
                    'questoes' => $questoes
                ]
            );

            break;


        /*
        ========================================================
        RESPONDER QUESTÃO
        ========================================================
        */

        case 'responder_questao':

            $idUsuario = exigirLogin();

            $idQuestao =
                (int)
                ($dados['id_questao'] ?? 0);

            $idAlternativa =
                (int)
                ($dados['id_alternativa'] ?? 0);

            if (
                $idQuestao <= 0 ||
                $idAlternativa <= 0
            ) {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'Questão ou alternativa inválida.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "SELECT
                    a.id_alternativa,
                    a.correta,
                    q.xp
                FROM alternativas a
                INNER JOIN questoes q
                    ON q.id_questao = a.id_questao
                WHERE a.id_alternativa = ?
                  AND q.id_questao = ?
                LIMIT 1"
            );

            $stmt->execute(
                [
                    $idAlternativa,
                    $idQuestao
                ]
            );

            $alternativa =
                $stmt->fetch();

            if (!$alternativa) {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'Alternativa não encontrada.'
                    ],
                    404
                );
            }

            $correta =
                (bool)
                $alternativa['correta'];

            $xp =
                $correta
                ? (int)$alternativa['xp']
                : 0;

            $pdo->beginTransaction();

            try {
                $stmt = $pdo->prepare(
                    "INSERT INTO estatisticas_usuario
                        (id_usuario, xp_total, nivel_atual)
                     VALUES (?, 0, 1)
                     ON CONFLICT (id_usuario) DO NOTHING"
                );
                $stmt->execute([$idUsuario]);

                $stmt = $pdo->prepare(
                    "SELECT id_usuario
                     FROM estatisticas_usuario
                     WHERE id_usuario = ?
                     FOR UPDATE"
                );
                $stmt->execute([$idUsuario]);

                $stmt = $pdo->prepare(
                    "INSERT INTO respostas_questoes
                        (
                            id_usuario,
                            id_questao,
                            id_alternativa,
                            correta,
                            xp_ganho,
                            tempo_segundos
                        )
                     VALUES
                        (?, ?, ?, ?, ?, ?)"
                );

                $stmt->execute(
                    [
                        $idUsuario,
                        $idQuestao,
                        $idAlternativa,
                        $correta ? 1 : 0,
                        $xp,
                        (int) ($dados['tempo_segundos'] ?? 0)
                    ]
                );

                $stmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(xp_ganho), 0) AS xp_total
                     FROM respostas_questoes
                     WHERE id_usuario = ?"
                );
                $stmt->execute([$idUsuario]);
                $xpTotal = (int) $stmt->fetchColumn();
                $nivelAtual = calcularNivelPorXp($xpTotal);

                $stmt = $pdo->prepare(
                    "UPDATE estatisticas_usuario
                     SET xp_total = ?,
                         nivel_atual = ?
                     WHERE id_usuario = ?"
                );
                $stmt->execute([$xpTotal, $nivelAtual, $idUsuario]);

                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                throw $e;
            }

            responder(
                [
                    'ok' => true,
                    'correta' => $correta,
                    'xp_ganho' => $xp,
                    'xp_total' => $xpTotal,
                    'nivel_atual' => $nivelAtual
                ]
            );

            break;


        /*
        ========================================================
        LIVROS
        ========================================================
        */

        case 'livros':

            exigirLogin();

            $busca =
                trim(
                    (string)
                    (
                        $dados['busca']
                        ?? $_GET['busca']
                        ?? ''
                    )
                );

            if ($busca !== '') {

                $stmt =
                    $pdo->prepare(
                        "SELECT
                            id_livro,
                            titulo,
                            autor,
                            genero,
                            descricao,
                            url_externa,
                            acesso_gratuito
                        FROM livros
                        WHERE ativo = 1
                          AND (
                              titulo LIKE ?
                              OR autor LIKE ?
                          )
                        ORDER BY titulo"
                    );

                $like =
                    '%' . $busca . '%';

                $stmt->execute(
                    [
                        $like,
                        $like
                    ]
                );

            } else {

                $stmt =
                    $pdo->query(
                        "SELECT
                            id_livro,
                            titulo,
                            autor,
                            genero,
                            descricao,
                            url_externa,
                            acesso_gratuito
                        FROM livros
                        WHERE ativo = 1
                        ORDER BY titulo"
                    );
            }

            responder(
                [
                    'ok' => true,
                    'livros' => $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        MATERIAIS
        ========================================================
        */

        case 'materiais':

            exigirLogin();

            $stmt =
                $pdo->query(
                    "SELECT
                        id_material,
                        titulo,
                        descricao,
                        tipo,
                        arquivo_url,
                        tamanho_bytes
                    FROM materiais
                    WHERE ativo = 1
                    ORDER BY titulo"
                );

            responder(
                [
                    'ok' => true,
                    'materiais' => $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        ESTATÍSTICAS
        ========================================================
        */

        case 'estatisticas':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    COALESCE(dias_estudados, 0)
                        AS dias_estudados,

                    COALESCE(horas_totais, 0)
                        AS horas_totais,

                    COALESCE(xp_total, 0)
                        AS xp_total,

                    COALESCE(nivel_atual, 1)
                        AS nivel_atual,

                    COALESCE(sequencia_atual, 0)
                        AS sequencia_atual,

                    COALESCE(maior_sequencia, 0)
                        AS maior_sequencia

                FROM estatisticas_usuario

                WHERE id_usuario = ?"
            );

            $stmt->execute(
                [
                    $idUsuario
                ]
            );

            $estatisticas =
                $stmt->fetch();

            if (!$estatisticas) {

                $estatisticas =
                    [
                        'dias_estudados' => 0,
                        'horas_totais' => 0,
                        'xp_total' => 0,
                        'nivel_atual' => 1,
                        'sequencia_atual' => 0,
                        'maior_sequencia' => 0
                    ];
            }

            $stmt = $pdo->prepare(
                "SELECT
                    COUNT(*) AS questoes_respondidas,
                    COALESCE(
                        ROUND(
                            100.0 * SUM(CASE WHEN correta = 1 THEN 1 ELSE 0 END)
                            / NULLIF(COUNT(*), 0),
                            0
                        ),
                        0
                    ) AS taxa_acerto
                 FROM respostas_questoes
                 WHERE id_usuario = ?"
            );
            $stmt->execute([$idUsuario]);
            $estatisticas = array_merge($estatisticas, $stmt->fetch());

            responder(
                [
                    'ok' => true,
                    'estatisticas' =>
                        $estatisticas
                ]
            );

            break;


        /*
        ========================================================
        REDAÇÕES
        ========================================================
        */

        case 'enviar_redacao':

            $idUsuario = exigirLogin();

            $idTema =
                !empty($dados['id_tema'])
                ? (int)$dados['id_tema']
                : null;

            $titulo =
                trim(
                    (string)
                    ($dados['titulo'] ?? '')
                );

            $texto =
                trim(
                    (string)
                    ($dados['texto'] ?? '')
                );

            if ($texto === '') {

                responder(
                    [
                        'ok' => false,
                        'erro' => 'A redação não pode estar vazia.'
                    ],
                    400
                );
            }

            $stmt =
                $pdo->prepare(
                    "INSERT INTO redacoes
                        (
                            id_usuario,
                            id_tema,
                            titulo,
                            texto,
                            status,
                            enviada_em
                        )
                     VALUES
                        (?, ?, ?, ?, 'ENVIADA', CURRENT_TIMESTAMP)
                     RETURNING id_redacao"
                );

            $stmt->execute(
                [
                    $idUsuario,
                    $idTema,
                    $titulo !== ''
                        ? $titulo
                        : null,
                    $texto
                ]
            );

            $idRedacao = (int)$stmt->fetchColumn();

            responder(
                [
                    'ok' => true,
                    'id_redacao' => $idRedacao,
                    'mensagem' =>
                        'Redação enviada com sucesso.'
                ]
            );

            break;


        /*
        ========================================================
        LISTAR REDAÇÕES
        ========================================================
        */

        case 'redacoes':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    r.id_redacao,
                    r.titulo,
                    r.texto,
                    r.status,
                    r.enviada_em,
                    r.corrigida_em,
                    r.nota,
                    t.titulo AS tema

                FROM redacoes r

                LEFT JOIN temas_redacao t
                    ON t.id_tema = r.id_tema

                WHERE r.id_usuario = ?

                ORDER BY r.id_redacao DESC"
            );

            $stmt->execute(
                [
                    $idUsuario
                ]
            );

            responder(
                [
                    'ok' => true,
                    'redacoes' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        TEMAS DE REDAÇÃO
        ========================================================
        */

        case 'temas_redacao':

            exigirLogin();

            $stmt =
                $pdo->query(
                    "SELECT
                        id_tema,
                        titulo,
                        descricao,
                        proposta
                    FROM temas_redacao
                    WHERE ativo = 1
                    ORDER BY criado_em DESC"
                );

            responder(
                [
                    'ok' => true,
                    'temas' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        CERTIFICADOS
        ========================================================
        */

        case 'certificados':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    ce.id_certificado,
                    ce.titulo,
                    ce.carga_horaria,
                    ce.data_emissao,
                    ce.codigo_validacao,
                    ce.url_certificado,
                    ce.status,
                    c.nome AS curso

                FROM certificados ce

                LEFT JOIN cursos c
                    ON c.id_curso = ce.id_curso

                WHERE ce.id_usuario = ?

                ORDER BY ce.data_emissao DESC"
            );

            $stmt->execute(
                [
                    $idUsuario
                ]
            );

            responder(
                [
                    'ok' => true,
                    'certificados' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        NOTIFICAÇÕES
        ========================================================
        */

        case 'notificacoes':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    id_notificacao,
                    titulo,
                    mensagem,
                    tipo,
                    lida,
                    criada_em

                FROM notificacoes

                WHERE id_usuario = ?

                ORDER BY criada_em DESC

                LIMIT 50"
            );

            $stmt->execute(
                [
                    $idUsuario
                ]
            );

            responder(
                [
                    'ok' => true,
                    'notificacoes' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        MARCAR NOTIFICAÇÃO COMO LIDA
        ========================================================
        */

        case 'ler_notificacao':

            $idUsuario = exigirLogin();

            $idNotificacao =
                (int)
                ($dados['id_notificacao'] ?? 0);

            $stmt = $pdo->prepare(
                "UPDATE notificacoes

                 SET lida = 1

                 WHERE id_notificacao = ?
                   AND id_usuario = ?"
            );

            $stmt->execute(
                [
                    $idNotificacao,
                    $idUsuario
                ]
            );

            responder(
                [
                    'ok' => true
                ]
            );

            break;


        /*
        ========================================================
        PLANOS
        ========================================================
        */

        case 'plano_estudo':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    id_plano_estudo,
                    id_usuario,
                    nome,
                    descricao,
                    data_inicio,
                    meta_diaria_minutos,
                    meta_semanal_minutos,
                    meta_questoes_dia,
                    ativo
                 FROM planos_estudo
                 WHERE id_usuario = ?
                   AND ativo = TRUE
                 LIMIT 1"
            );
            $stmt->execute([$idUsuario]);
            $plano = $stmt->fetch();

            $agenda = [];
            if ($plano) {
                $stmt = $pdo->prepare(
                    "SELECT
                        id_agenda,
                        data_estudo,
                        horario,
                        titulo,
                        descricao,
                        tipo,
                        concluido,
                        tempo_planejado_minutos
                     FROM agenda_estudos
                     WHERE id_plano_estudo = ?
                     ORDER BY data_estudo, horario, id_agenda"
                );
                $stmt->execute([(int)$plano['id_plano_estudo']]);
                $agenda = $stmt->fetchAll();
            }

            responder(
                [
                    'ok' => true,
                    'plano' => $plano ?: [
                        'meta_diaria_minutos' => 120,
                        'meta_semanal_minutos' => 840,
                        'meta_questoes_dia' => 20
                    ],
                    'agenda' => $agenda
                ]
            );

            break;


        case 'salvar_plano_estudo':

            $idUsuario = exigirLogin();
            $diaria = max(30, min(480, (int)($dados['diaria'] ?? 120)));
            $semanal = max($diaria, min(3360, (int)($dados['semanal'] ?? ($diaria * 7))));
            $questoesDia = max(1, min(300, (int)($dados['questoes'] ?? 20)));

            $stmt = $pdo->prepare(
                "INSERT INTO planos_estudo
                    (
                        id_usuario,
                        meta_diaria_minutos,
                        meta_semanal_minutos,
                        meta_questoes_dia
                    )
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT (id_usuario) DO UPDATE
                 SET meta_diaria_minutos = EXCLUDED.meta_diaria_minutos,
                     meta_semanal_minutos = EXCLUDED.meta_semanal_minutos,
                     meta_questoes_dia = EXCLUDED.meta_questoes_dia,
                     ativo = TRUE"
            );
            $stmt->execute([$idUsuario, $diaria, $semanal, $questoesDia]);

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Metas do plano salvas.'
                ]
            );

            break;


        case 'adicionar_agenda_estudo':

            $idUsuario = exigirLogin();
            $data = (string)($dados['data'] ?? date('Y-m-d'));
            $horario = (string)($dados['horario'] ?? '09:00');
            $titulo = trim((string)($dados['titulo'] ?? ''));
            $tipo = (string)($dados['tipo'] ?? 'OUTRO');
            $minutos = max(0, min(1440, (int)($dados['minutos'] ?? 60)));
            $tiposPermitidos = [
                'CURSO',
                'QUESTOES',
                'SIMULADO',
                'REDACAO',
                'LEITURA',
                'MATERIAL',
                'OUTRO'
            ];

            $dataValida = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $data, $partes)
                && checkdate((int)$partes[2], (int)$partes[3], (int)$partes[1]);
            $horarioValido = preg_match('/^(\d{2}):(\d{2})$/', $horario, $partesHorario)
                && (int)$partesHorario[1] < 24
                && (int)$partesHorario[2] < 60;
            $comprimentoTitulo = preg_match_all('/./us', $titulo);

            if (
                $titulo === ''
                || $comprimentoTitulo === false
                || $comprimentoTitulo > 200
                || !$dataValida
                || !$horarioValido
                || !in_array($tipo, $tiposPermitidos, true)
            ) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Confira os dados da atividade.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "INSERT INTO planos_estudo (id_usuario)
                 VALUES (?)
                 ON CONFLICT (id_usuario) DO UPDATE
                 SET ativo = TRUE"
            );
            $stmt->execute([$idUsuario]);

            $stmt = $pdo->prepare(
                "SELECT id_plano_estudo
                 FROM planos_estudo
                 WHERE id_usuario = ?
                   AND ativo = TRUE
                 LIMIT 1"
            );
            $stmt->execute([$idUsuario]);
            $idPlano = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare(
                "INSERT INTO agenda_estudos
                    (
                        id_plano_estudo,
                        data_estudo,
                        horario,
                        titulo,
                        tipo,
                        tempo_planejado_minutos
                    )
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$idPlano, $data, $horario, $titulo, $tipo, $minutos]);

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Atividade adicionada à agenda.'
                ]
            );

            break;


        case 'concluir_agenda_estudo':

            $idUsuario = exigirLogin();
            $idAgenda = (int)($dados['id_agenda'] ?? 0);

            if ($idAgenda <= 0) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Atividade inválida.'
                    ],
                    400
                );
            }

            $stmt = $pdo->prepare(
                "UPDATE agenda_estudos a
                 SET concluido = TRUE,
                     tempo_real_minutos = CASE
                         WHEN a.tempo_real_minutos = 0
                         THEN a.tempo_planejado_minutos
                         ELSE a.tempo_real_minutos
                     END
                 FROM planos_estudo p
                 WHERE a.id_agenda = ?
                   AND a.id_plano_estudo = p.id_plano_estudo
                   AND p.id_usuario = ?"
            );
            $stmt->execute([$idAgenda, $idUsuario]);

            if ($stmt->rowCount() === 0) {
                responder(
                    [
                        'ok' => false,
                        'erro' => 'Atividade não encontrada.'
                    ],
                    404
                );
            }

            responder(
                [
                    'ok' => true,
                    'mensagem' => 'Atividade marcada como concluída.'
                ]
            );

            break;


        case 'planos':

            $stmt =
                $pdo->query(
                    "SELECT
                        id_plano,
                        nome,
                        tipo,
                        valor,
                        duracao_dias,
                        descricao

                    FROM planos_assinatura

                    WHERE ativo = 1

                    ORDER BY valor"
                );

            responder(
                [
                    'ok' => true,
                    'planos' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        ASSINATURA
        ========================================================
        */

        case 'assinatura':

            $idUsuario = exigirLogin();

            $stmt = $pdo->prepare(
                "SELECT
                    a.id_assinatura,
                    p.nome AS plano,
                    p.tipo,
                    p.valor,
                    a.data_inicio,
                    a.data_fim,
                    a.status,
                    a.renovacao_automatica

                FROM assinaturas a

                INNER JOIN planos_assinatura p
                    ON p.id_plano = a.id_plano

                WHERE a.id_usuario = ?

                ORDER BY a.id_assinatura DESC

                LIMIT 1"
            );

            $stmt->execute(
                [
                    $idUsuario
                ]
            );

            responder(
                [
                    'ok' => true,
                    'assinatura' =>
                        $stmt->fetch() ?: null
                ]
            );

            break;


        /*
        ========================================================
        RANKING
        ========================================================
        */

        case 'ranking':

            exigirLogin();

            $limite =
                min(
                    100,
                    max(
                        1,
                        (int)
                        (
                            $dados['limite']
                            ?? $_GET['limite']
                            ?? 20
                        )
                    )
                );

            $stmt =
                $pdo->query(
                    "SELECT
                        u.id_usuario,
                        u.nome,
                        COALESCE(
                            e.xp_total,
                            0
                        ) AS xp_total,

                        COALESCE(
                            e.nivel_atual,
                            1
                        ) AS nivel_atual

                    FROM usuarios u

                    LEFT JOIN estatisticas_usuario e
                        ON e.id_usuario =
                           u.id_usuario

                    WHERE u.status = 'ATIVO'

                    ORDER BY
                        xp_total DESC,
                        u.nome ASC

                    LIMIT " . $limite
                );

            responder(
                [
                    'ok' => true,
                    'ranking' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        BUSCA
        ========================================================
        */

        case 'buscar':

            exigirLogin();

            $q =
                trim(
                    (string)
                    (
                        $dados['q']
                        ?? $_GET['q']
                        ?? ''
                    )
                );

            if ($q === '') {

                responder(
                    [
                        'ok' => true,
                        'resultados' => []
                    ]
                );
            }

            $like =
                '%' . $q . '%';

            $stmt =
                $pdo->prepare(
                    "SELECT
                        'curso' AS tipo,
                        id_curso AS id,
                        nome AS titulo,
                        descricao

                    FROM cursos

                    WHERE ativo = 1

                    AND (
                        nome LIKE ?
                        OR descricao LIKE ?
                    )

                    UNION ALL

                    SELECT
                        'livro' AS tipo,
                        id_livro AS id,
                        titulo,
                        descricao

                    FROM livros

                    WHERE ativo = 1

                    AND (
                        titulo LIKE ?
                        OR autor LIKE ?
                    )

                    UNION ALL

                    SELECT
                        'material' AS tipo,
                        id_material AS id,
                        titulo,
                        descricao

                    FROM materiais

                    WHERE ativo = 1

                    AND (
                        titulo LIKE ?
                        OR descricao LIKE ?
                    )

                    ORDER BY titulo

                    LIMIT 50"
                );

            $stmt->execute(
                [
                    $like,
                    $like,
                    $like,
                    $like,
                    $like,
                    $like
                ]
            );

            responder(
                [
                    'ok' => true,
                    'resultados' =>
                        $stmt->fetchAll()
                ]
            );

            break;


        /*
        ========================================================
        AÇÃO NÃO ENCONTRADA
        ========================================================
        */

        default:

            responder(
                [
                    'ok' => false,
                    'erro' => 'Ação não encontrada.'
                ],
                404
            );
    }

} catch (PDOException $e) {

    responder(
        [
            'ok' => false,
            'erro' => 'Erro de banco de dados.',
            'detalhes' => $e->getMessage()
        ],
        500
    );

} catch (Throwable $e) {

    responder(
        [
            'ok' => false,
            'erro' => 'Erro interno da API.',
            'detalhes' => $e->getMessage()
        ],
        500
    );
}
?>
