<?php

namespace Tests\Feature\Movimentacoes;

use App\Enums\TipoMovimentacaoEnum;
use App\Models\Categoria;
use App\Models\Movimentacao;
use App\Models\Parcela;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Enviar o saldo do mês para o mês seguinte: um GASTO no último dia do mês de origem e um GANHO
 * de mesmo valor no dia 1 do mês seguinte. A listagem informa quando o envio está disponível.
 */
class EnvioDeSaldoTest extends TestCase
{
    use RefreshDatabase;

    private const DESCRICAO_SAIDA = 'Saldo enviado para dezembro de 2026';

    private const DESCRICAO_ENTRADA = 'Saldo recebido de novembro de 2026';

    private const NOVEMBRO = ['tipo' => 'todos', 'data_inicio' => '2026-11-01', 'data_fim' => '2026-11-30'];

    private const DEZEMBRO = ['tipo' => 'todos', 'data_inicio' => '2026-12-01', 'data_fim' => '2026-12-31'];

    private User $user;

    private Categoria $outrosGanho;

    private Categoria $outrosGasto;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-30 10:00:00');

        $this->user = User::factory()->create();
        $this->outrosGanho = Categoria::factory()->create(['user_id' => null, 'nome' => 'Outros', 'tipo' => TipoMovimentacaoEnum::GANHO->value]);
        $this->outrosGasto = Categoria::factory()->create(['user_id' => null, 'nome' => 'Outros', 'tipo' => TipoMovimentacaoEnum::GASTO->value]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_envia_o_saldo_do_mes_para_o_mes_seguinte(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->enviaSaldo(11, 2026)
            ->assertRedirect()
            ->assertSessionHas('success', 'Saldo de R$ 100,00 enviado para dezembro de 2026.');

        $lancamentos = $this->lancamentosDoEnvio();
        $this->assertCount(2, $lancamentos);

        $saida = $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GASTO);
        $this->assertSame('2026-11-30', $saida->data->toDateString());
        $this->assertEquals(100, $saida->valor);
        $this->assertSame(self::DESCRICAO_SAIDA, $saida->descricao);
        $this->assertSame($this->outrosGasto->id, $saida->categoria_id);
        $this->assertSame($this->user->id, $saida->user_id);
        $this->assertSame(1, $saida->getAttribute('parcelas'));

        $entrada = $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GANHO);
        $this->assertSame('2026-12-01', $entrada->data->toDateString());
        $this->assertEquals(100, $entrada->valor);
        $this->assertSame(self::DESCRICAO_ENTRADA, $entrada->descricao);
        $this->assertSame($this->outrosGanho->id, $entrada->categoria_id);
        $this->assertSame($this->user->id, $entrada->user_id);
        $this->assertSame(1, $entrada->getAttribute('parcelas'));

        $this->assertSame(0, Parcela::count());
    }

    public function test_saldo_do_mes_de_origem_zera_e_o_do_destino_recebe_o_valor(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->enviaSaldo(11, 2026);

        $this->assertEquals(0, $this->propsDaListagem(self::NOVEMBRO)['totais']['total']);
        $this->assertEquals(100, $this->propsDaListagem(self::DEZEMBRO)['totais']['total']);
    }

    public function test_envio_de_dezembro_cai_em_janeiro_do_ano_seguinte(): void
    {
        Carbon::setTestNow('2026-12-31 10:00:00');
        $this->criaSaldo('2026-12-10', ganho: 300, gasto: 50);

        $this->enviaSaldo(12, 2026)
            ->assertSessionHas('success', 'Saldo de R$ 250,00 enviado para janeiro de 2027.');

        $lancamentos = $this->lancamentosDoEnvio();
        $saida = $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GASTO);
        $entrada = $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GANHO);

        $this->assertSame('2026-12-31', $saida->data->toDateString());
        $this->assertSame('Saldo enviado para janeiro de 2027', $saida->descricao);
        $this->assertSame('2027-01-01', $entrada->data->toDateString());
        $this->assertSame('Saldo recebido de dezembro de 2026', $entrada->descricao);
    }

    public function test_gasto_de_saida_em_fevereiro_bissexto_fica_no_dia_29(): void
    {
        Carbon::setTestNow('2028-02-29 10:00:00');
        $this->criaSaldo('2028-02-10', ganho: 80, gasto: 0);

        $this->enviaSaldo(2, 2028)->assertSessionHas('success');

        $lancamentos = $this->lancamentosDoEnvio();
        $this->assertSame('2028-02-29', $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GASTO)->data->toDateString());
        $this->assertSame('2028-03-01', $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GANHO)->data->toDateString());
    }

    public function test_valor_enviado_e_arredondado_em_centavos(): void
    {
        $this->criaMovimentacao('2026-11-05', TipoMovimentacaoEnum::GANHO, 0.10);
        $this->criaMovimentacao('2026-11-06', TipoMovimentacaoEnum::GANHO, 0.20);
        $this->criaMovimentacao('2026-11-07', TipoMovimentacaoEnum::GASTO, 0.05);

        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('success', 'Saldo de R$ 0,25 enviado para dezembro de 2026.');

        $this->lancamentosDoEnvio()->each(fn (Movimentacao $lancamento) => $this->assertSame('0.25', number_format((float) $lancamento->valor, 2, '.', '')));
    }

    public function test_falha_no_segundo_lancamento_nao_deixa_o_primeiro_gravado(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $existentes = Movimentacao::count();

        $criadas = 0;
        Movimentacao::creating(function () use (&$criadas): void {
            if (++$criadas === 2) {
                throw new RuntimeException('Falha simulada no segundo lançamento.');
            }
        });

        $this->enviaSaldo(11, 2026)->assertStatus(500);

        $this->assertSame(2, $criadas);
        $this->assertSame($existentes, Movimentacao::count());
    }

    public function test_nao_envia_quando_o_saldo_e_zero(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 400, gasto: 400);

        $this->enviaSaldo(11, 2026)
            ->assertRedirect()
            ->assertSessionHas('error', 'Não há saldo disponível em novembro de 2026 para enviar.');

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    public function test_nao_envia_quando_o_saldo_e_negativo(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 300, gasto: 400);

        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('error', 'Não há saldo disponível em novembro de 2026 para enviar.');

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    public function test_residuo_de_ponto_flutuante_nao_vira_envio_de_zero(): void
    {
        $this->criaMovimentacao('2026-11-05', TipoMovimentacaoEnum::GANHO, 0.10);
        $this->criaMovimentacao('2026-11-06', TipoMovimentacaoEnum::GANHO, 0.20);
        $this->criaMovimentacao('2026-11-07', TipoMovimentacaoEnum::GASTO, 0.30);

        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('error', 'Não há saldo disponível em novembro de 2026 para enviar.');

        $this->assertCount(0, $this->lancamentosDoEnvio());
        $this->assertNull($this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo']);
    }

    public function test_segundo_envio_seguido_nao_duplica(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->enviaSaldo(11, 2026)->assertSessionHas('success');
        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('error', 'Não há saldo disponível em novembro de 2026 para enviar.');

        $this->assertCount(2, $this->lancamentosDoEnvio());
    }

    public function test_nao_envia_saldo_de_mes_futuro(): void
    {
        $this->criaSaldo('2026-12-10', ganho: 500, gasto: 0);

        $this->enviaSaldo(12, 2026)
            ->assertRedirect()
            ->assertSessionHas('error', 'Só é possível enviar o saldo do mês atual ou de meses anteriores.');

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    /**
     * O servidor roda em UTC: às 22h de 30/11 em Brasília ele já está em 01/12.
     */
    public function test_envia_o_mes_que_terminou_quando_o_servidor_ja_virou_o_mes(): void
    {
        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->enviaSaldo(11, 2026)->assertSessionHas('success');

        $this->assertCount(2, $this->lancamentosDoEnvio());
    }

    public function test_nao_envia_saldo_acima_do_valor_maximo(): void
    {
        $this->criaMovimentacao('2026-11-05', TipoMovimentacaoEnum::GANHO, 60000000);
        $this->criaMovimentacao('2026-11-06', TipoMovimentacaoEnum::GANHO, 60000000);

        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('error', 'O saldo de novembro de 2026 é maior que o valor máximo de uma movimentação.');

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    public function test_nao_envia_sem_categoria_outros(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->outrosGanho->delete();

        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('error', 'Cadastre a categoria "Outros" de ganho e de gasto para enviar o saldo.');

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('payloadsInvalidos')]
    public function test_valida_mes_e_ano(array $payload, string $campoComErro): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->actingAs($this->user)
            ->post(route('movimentacoes.enviarSaldo'), $payload)
            ->assertSessionHasErrors($campoComErro);

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function payloadsInvalidos(): array
    {
        return [
            'sem mês' => [['ano' => 2026], 'mes'],
            'sem ano' => [['mes' => 11], 'ano'],
            'mês zero' => [['mes' => 0, 'ano' => 2026], 'mes'],
            'mês treze' => [['mes' => 13, 'ano' => 2026], 'mes'],
            'mês em texto' => [['mes' => 'novembro', 'ano' => 2026], 'mes'],
            'ano antes de 2000' => [['mes' => 11, 'ano' => 1999], 'ano'],
            'ano em texto' => [['mes' => 11, 'ano' => 'abc'], 'ano'],
        ];
    }

    public function test_calculo_ignora_gastos_futuros_outros_meses_e_outros_usuarios(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->criaMovimentacao('2026-11-12', TipoMovimentacaoEnum::GASTO_FUTURO, 900);
        $this->criaMovimentacao('2026-10-31', TipoMovimentacaoEnum::GANHO, 700);
        $this->criaMovimentacao('2026-12-01', TipoMovimentacaoEnum::GANHO, 800);
        Movimentacao::factory()->for(User::factory())->create([
            'data' => '2026-11-10',
            'tipo' => TipoMovimentacaoEnum::GANHO->value,
            'valor' => 5000,
        ]);

        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('success', 'Saldo de R$ 100,00 enviado para dezembro de 2026.');

        $lancamentos = $this->lancamentosDoEnvio();
        $this->assertCount(2, $lancamentos);
        $lancamentos->each(function (Movimentacao $lancamento): void {
            $this->assertEquals(100, $lancamento->valor);
            $this->assertSame($this->user->id, $lancamento->user_id);
        });
    }

    public function test_categoria_outros_global_tem_preferencia_sobre_a_do_usuario(): void
    {
        Categoria::factory()->create(['user_id' => $this->user->id, 'nome' => 'outros', 'tipo' => TipoMovimentacaoEnum::GASTO->value]);
        Categoria::factory()->create(['user_id' => $this->user->id, 'nome' => 'outros', 'tipo' => TipoMovimentacaoEnum::GANHO->value]);
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->enviaSaldo(11, 2026)->assertSessionHas('success');

        $lancamentos = $this->lancamentosDoEnvio();
        $this->assertSame($this->outrosGasto->id, $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GASTO)->categoria_id);
        $this->assertSame($this->outrosGanho->id, $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GANHO)->categoria_id);
    }

    public function test_sem_categoria_outros_global_usa_a_do_usuario(): void
    {
        $this->outrosGanho->delete();
        $this->outrosGasto->delete();
        $gastoDoUsuario = Categoria::factory()->create(['user_id' => $this->user->id, 'nome' => 'Outros', 'tipo' => TipoMovimentacaoEnum::GASTO->value]);
        $ganhoDoUsuario = Categoria::factory()->create(['user_id' => $this->user->id, 'nome' => 'Outros', 'tipo' => TipoMovimentacaoEnum::GANHO->value]);
        Categoria::factory()->create(['user_id' => User::factory(), 'nome' => 'Outros', 'tipo' => TipoMovimentacaoEnum::GANHO->value]);
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->enviaSaldo(11, 2026)->assertSessionHas('success');

        $lancamentos = $this->lancamentosDoEnvio();
        $this->assertSame($gastoDoUsuario->id, $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GASTO)->categoria_id);
        $this->assertSame($ganhoDoUsuario->id, $lancamentos->firstWhere('tipo', TipoMovimentacaoEnum::GANHO)->categoria_id);
    }

    public function test_visitante_e_redirecionado_para_o_login(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $this->post(route('movimentacoes.enviarSaldo'), ['mes' => 11, 'ano' => 2026])
            ->assertRedirect(route('login'));

        $this->assertCount(0, $this->lancamentosDoEnvio());
    }

    public function test_reenvio_apos_novo_ganho_cria_um_segundo_par(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->enviaSaldo(11, 2026)->assertSessionHas('success');

        $this->criaMovimentacao('2026-11-20', TipoMovimentacaoEnum::GANHO, 50);
        $this->enviaSaldo(11, 2026)
            ->assertSessionHas('success', 'Saldo de R$ 50,00 enviado para dezembro de 2026.');

        $lancamentos = $this->lancamentosDoEnvio();
        $this->assertCount(4, $lancamentos);
        $this->assertEquals(150, $lancamentos->where('tipo', TipoMovimentacaoEnum::GANHO)->sum('valor'));
        $this->assertEquals(150, $lancamentos->where('tipo', TipoMovimentacaoEnum::GASTO)->sum('valor'));
    }

    /**
     * Os dois lançamentos não têm vínculo no banco: excluir só a saída devolve o saldo ao mês de
     * origem e o envio volta a ser oferecido. É mau uso conhecido, documentado aqui.
     */
    public function test_excluir_so_o_gasto_de_saida_libera_um_novo_envio(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->enviaSaldo(11, 2026)->assertSessionHas('success');
        $this->assertNull($this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo']);

        $this->lancamentosDoEnvio()->firstWhere('tipo', TipoMovimentacaoEnum::GASTO)->delete();

        $this->assertEquals(100, $this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo']['valor']);
    }

    public function test_listagem_informa_o_envio_disponivel_para_o_mes_exibido(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $props = $this->propsDaListagem(self::NOVEMBRO);

        $this->assertEquals([
            'mes' => 11,
            'ano' => 2026,
            'valor' => 100,
            'origem' => 'novembro de 2026',
            'destino' => 'dezembro de 2026',
            'data_saida' => '2026-11-30',
            'data_entrada' => '2026-12-01',
        ], $props['envioDeSaldo']);
        $this->assertEquals($props['totais']['total'], $props['envioDeSaldo']['valor']);

        $this->enviaSaldo($props['envioDeSaldo']['mes'], $props['envioDeSaldo']['ano']);

        $this->lancamentosDoEnvio()->each(fn (Movimentacao $lancamento) => $this->assertEquals($props['envioDeSaldo']['valor'], $lancamento->valor));
    }

    public function test_listagem_sem_datas_usa_o_mes_atual(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $envio = $this->propsDaListagem(['tipo' => 'todos'])['envioDeSaldo'];

        $this->assertSame(11, $envio['mes']);
        $this->assertSame(2026, $envio['ano']);
        $this->assertEquals(100, $envio['valor']);
    }

    public function test_listagem_com_mes_e_ano_sem_datas(): void
    {
        $this->criaSaldo('2026-10-10', ganho: 250, gasto: 50);

        $envio = $this->propsDaListagem(['tipo' => 'todos', 'mes' => 10, 'ano' => 2026])['envioDeSaldo'];

        $this->assertSame(10, $envio['mes']);
        $this->assertSame(2026, $envio['ano']);
        $this->assertEquals(200, $envio['valor']);
        $this->assertSame('novembro de 2026', $envio['destino']);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('listagensSemEnvio')]
    public function test_envio_indisponivel(array $query, float $ganho, float $gasto, string $dataDasMovimentacoes): void
    {
        $this->criaSaldo($dataDasMovimentacoes, $ganho, $gasto);

        $props = $this->propsDaListagem($query);

        $this->assertArrayHasKey('envioDeSaldo', $props);
        $this->assertNull($props['envioDeSaldo']);
    }

    /**
     * @return array<string, array{array<string, mixed>, float, float, string}>
     */
    public static function listagensSemEnvio(): array
    {
        return [
            'aba ganho' => [['tipo' => 'ganho'] + self::NOVEMBRO, 500, 400, '2026-11-10'],
            'aba gasto' => [['tipo' => 'gasto'] + self::NOVEMBRO, 500, 400, '2026-11-10'],
            'aba gasto futuro' => [['tipo' => 'gasto futuro', 'mes' => 11, 'ano' => 2026], 500, 400, '2026-11-10'],
            'todo o histórico' => [self::NOVEMBRO + ['historico' => 1], 500, 400, '2026-11-10'],
            'busca preenchida' => [self::NOVEMBRO + ['busca' => 'mercado'], 500, 400, '2026-11-10'],
            'período parcial' => [['tipo' => 'todos', 'data_inicio' => '2026-11-01', 'data_fim' => '2026-11-15'], 500, 400, '2026-11-10'],
            'período de dois meses' => [['tipo' => 'todos', 'data_inicio' => '2026-10-01', 'data_fim' => '2026-11-30'], 500, 400, '2026-11-10'],
            'só data inicial' => [['tipo' => 'todos', 'data_inicio' => '2026-11-01'], 500, 400, '2026-11-10'],
            'só data final' => [['tipo' => 'todos', 'data_fim' => '2026-11-30'], 500, 400, '2026-11-10'],
            'saldo zero' => [self::NOVEMBRO, 400, 400, '2026-11-10'],
            'saldo negativo' => [self::NOVEMBRO, 300, 400, '2026-11-10'],
            'mês futuro' => [self::DEZEMBRO, 500, 400, '2026-12-10'],
        ];
    }

    public function test_listagem_nao_oferece_envio_acima_do_valor_maximo(): void
    {
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->criaMovimentacao('2026-11-05', TipoMovimentacaoEnum::GANHO, 60000000);
        $this->criaMovimentacao('2026-11-06', TipoMovimentacaoEnum::GANHO, 60000000);

        $this->assertNull($this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo']);
        $this->assertNull($this->propsDaListagem(self::DEZEMBRO)['envioDoMesAnterior']);
    }

    public function test_listagem_oferece_o_mes_que_terminou_quando_o_servidor_ja_virou_o_mes(): void
    {
        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $envio = $this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo'];

        $this->assertSame(11, $envio['mes']);
        $this->assertEquals(100, $envio['valor']);
    }

    public function test_envio_some_da_listagem_depois_de_enviado(): void
    {
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->assertNotNull($this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo']);

        $this->enviaSaldo(11, 2026);

        $this->assertNull($this->propsDaListagem(self::NOVEMBRO)['envioDeSaldo']);
    }

    public function test_mes_atual_oferece_trazer_o_saldo_do_mes_anterior(): void
    {
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);

        $props = $this->propsDaListagem(self::DEZEMBRO);

        $this->assertEquals([
            'mes' => 11,
            'ano' => 2026,
            'valor' => 100,
            'origem' => 'novembro de 2026',
            'destino' => 'dezembro de 2026',
            'data_saida' => '2026-11-30',
            'data_entrada' => '2026-12-01',
        ], $props['envioDoMesAnterior']);
    }

    public function test_janeiro_oferece_trazer_o_saldo_de_dezembro_do_ano_anterior(): void
    {
        Carbon::setTestNow('2027-01-03 10:00:00');
        $this->criaSaldo('2026-12-10', ganho: 300, gasto: 50);

        $envio = $this->propsDaListagem(['tipo' => 'todos', 'data_inicio' => '2027-01-01', 'data_fim' => '2027-01-31'])['envioDoMesAnterior'];

        $this->assertSame(12, $envio['mes']);
        $this->assertSame(2026, $envio['ano']);
        $this->assertEquals(250, $envio['valor']);
        $this->assertSame('dezembro de 2026', $envio['origem']);
        $this->assertSame('janeiro de 2027', $envio['destino']);
        $this->assertSame('2026-12-31', $envio['data_saida']);
        $this->assertSame('2027-01-01', $envio['data_entrada']);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('listagensSemSaldoAnterior')]
    public function test_saldo_do_mes_anterior_indisponivel(array $query, float $ganho, float $gasto, string $dataDasMovimentacoes): void
    {
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->criaSaldo($dataDasMovimentacoes, $ganho, $gasto);

        $props = $this->propsDaListagem($query);

        $this->assertArrayHasKey('envioDoMesAnterior', $props);
        $this->assertNull($props['envioDoMesAnterior']);
    }

    /**
     * @return array<string, array{array<string, mixed>, float, float, string}>
     */
    public static function listagensSemSaldoAnterior(): array
    {
        return [
            'mês anterior com saldo zero' => [self::DEZEMBRO, 400, 400, '2026-11-10'],
            'mês anterior com saldo negativo' => [self::DEZEMBRO, 300, 400, '2026-11-10'],
            'mês exibido não é o atual' => [self::NOVEMBRO, 500, 400, '2026-10-10'],
            'aba ganho' => [['tipo' => 'ganho'] + self::DEZEMBRO, 500, 400, '2026-11-10'],
            'todo o histórico' => [self::DEZEMBRO + ['historico' => 1], 500, 400, '2026-11-10'],
            'busca preenchida' => [self::DEZEMBRO + ['busca' => 'mercado'], 500, 400, '2026-11-10'],
            'período parcial' => [['tipo' => 'todos', 'data_inicio' => '2026-12-01', 'data_fim' => '2026-12-15'], 500, 400, '2026-11-10'],
        ];
    }

    public function test_mes_atual_pode_oferecer_trazer_e_enviar_ao_mesmo_tempo(): void
    {
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->criaMovimentacao('2026-12-02', TipoMovimentacaoEnum::GANHO, 50);

        $props = $this->propsDaListagem(self::DEZEMBRO);

        $this->assertEquals(100, $props['envioDoMesAnterior']['valor']);
        $this->assertSame(11, $props['envioDoMesAnterior']['mes']);
        $this->assertEquals(50, $props['envioDeSaldo']['valor']);
        $this->assertSame(12, $props['envioDeSaldo']['mes']);
        $this->assertSame('janeiro de 2027', $props['envioDeSaldo']['destino']);
    }

    public function test_trazer_o_saldo_do_mes_anterior_atualiza_as_duas_props(): void
    {
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->criaSaldo('2026-11-10', ganho: 500, gasto: 400);
        $this->criaMovimentacao('2026-12-02', TipoMovimentacaoEnum::GANHO, 50);

        $this->enviaSaldo(11, 2026)->assertSessionHas('success');

        $props = $this->propsDaListagem(self::DEZEMBRO);
        $this->assertNull($props['envioDoMesAnterior']);
        $this->assertEquals(150, $props['envioDeSaldo']['valor']);
    }

    private function enviaSaldo(int $mes, int $ano): TestResponse
    {
        return $this->actingAs($this->user)
            ->from(route('movimentacoes.index'))
            ->post(route('movimentacoes.enviarSaldo'), ['mes' => $mes, 'ano' => $ano]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function propsDaListagem(array $query): array
    {
        return $this->actingAs($this->user)
            ->get(route('movimentacoes.index', $query))
            ->assertOk()
            ->viewData('page')['props'];
    }

    /**
     * Movimentações lançadas pelo envio de saldo, de qualquer usuário.
     *
     * @return Collection<int, Movimentacao>
     */
    private function lancamentosDoEnvio(): Collection
    {
        return Movimentacao::query()
            ->where(fn ($query) => $query
                ->where('descricao', 'like', 'Saldo enviado para %')
                ->orWhere('descricao', 'like', 'Saldo recebido de %'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Cria um ganho e um gasto na data informada, deixando o mês com saldo de $ganho − $gasto.
     */
    private function criaSaldo(string $data, float $ganho, float $gasto): void
    {
        if ($ganho > 0) {
            $this->criaMovimentacao($data, TipoMovimentacaoEnum::GANHO, $ganho);
        }

        if ($gasto > 0) {
            $this->criaMovimentacao($data, TipoMovimentacaoEnum::GASTO, $gasto);
        }
    }

    private function criaMovimentacao(string $data, TipoMovimentacaoEnum $tipo, float $valor): Movimentacao
    {
        return Movimentacao::factory()->for($this->user)->create([
            'data' => $data,
            'tipo' => $tipo->value,
            'valor' => $valor,
            'descricao' => 'Movimentação de teste',
        ]);
    }
}
