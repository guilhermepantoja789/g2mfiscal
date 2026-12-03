<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Services\NfseNacionalService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NfseNacionalServiceDhEmiTest extends TestCase
{
    public function test_resolver_data_emissao_dps_aplies_default_300s_backdate(): void
    {
        Config::set('services.nfse_nacional.dhemi_backdate_seconds', 300);

        $agora = CarbonImmutable::parse('2026-12-03 12:10:00', 'America/Sao_Paulo');
        $dhEmi = NfseNacionalService::resolverDataEmissaoDps([], $agora);

        $this->assertSame('2026-12-03T12:05:00-03:00', $dhEmi);
    }

    public function test_resolver_data_emissao_dps_respects_custom_backdate_config(): void
    {
        Config::set('services.nfse_nacional.dhemi_backdate_seconds', 90);

        $agora = CarbonImmutable::parse('2026-12-03 12:10:00', 'America/Sao_Paulo');
        $dhEmi = NfseNacionalService::resolverDataEmissaoDps([], $agora);

        $this->assertSame('2026-12-03T12:08:30-03:00', $dhEmi);
    }

    public function test_resolver_data_emissao_dps_respects_explicit_dh_emi_override(): void
    {
        $override = CarbonImmutable::parse('2026-12-03 11:45:00', 'America/Sao_Paulo');
        $dhEmi = NfseNacionalService::resolverDataEmissaoDps(['dh_emi' => $override]);

        $this->assertSame('2026-12-03T11:45:00-03:00', $dhEmi);
    }

    public function test_emitir_nota_retries_with_sefin_http_date_when_rejected_as_future_dhemi(): void
    {
        Config::set('services.nfse_nacional.tp_amb', 2);

        $sefinDateGmt = 'Thu, 03 Dec 2026 14:50:00 GMT'; // 11:50:00-03:00
        $xmlNfseAutorizado = base64_encode(gzencode('<NFSe><infNFSe><nNFSe>42</nNFSe><cVerif>ABC123</cVerif></infNFSe></NFSe>', 9));

        $attempt = 0;
        $capturedDhEmis = [];

        Http::fake(function ($request) use (&$attempt, &$capturedDhEmis, $sefinDateGmt, $xmlNfseAutorizado) {
            $attempt++;
            $body = json_decode($request->body(), true);
            $xml = gzdecode(base64_decode($body['dpsXmlGZipB64']));
            if (preg_match('/<dhEmi>([^<]+)<\/dhEmi>/', $xml, $m)) {
                $capturedDhEmis[] = $m[1];
            }

            if ($attempt === 1) {
                return Http::response([
                    'erros' => [
                        [
                            'Codigo' => 'E0006',
                            'Descricao' => 'A data de emissão da DPS não pode ser posterior à data do seu processamento.',
                        ],
                    ],
                ], 400, ['Date' => $sefinDateGmt]);
            }

            return Http::response([
                'chaveAcesso' => '13026032211111111000111000000000000042261200000000',
                'nfseXmlGZipB64' => $xmlNfseAutorizado,
            ], 200, ['Date' => $sefinDateGmt]);
        });

        $empresa = new Empresa;
        $service = new class($empresa) extends NfseNacionalService
        {
            public function __construct(Empresa $empresa)
            {
                $this->empresa = $empresa;
            }

            protected function gerarXmlAssinado(array $dados)
            {
                $dhEmi = self::resolverDataEmissaoDps($dados);

                return "<DPS><infDPS><dhEmi>{$dhEmi}</dhEmi></infDPS></DPS>";
            }
        };

        $retorno = $service->emitirNota(['numero' => 1, 'competencia' => '2026-12-03']);

        $this->assertTrue($retorno['sucesso']);
        $this->assertSame('42', $retorno['numero_nota']);
        $this->assertSame(2, $attempt);
        $this->assertCount(2, $capturedDhEmis);
        // Segunda tentativa deve usar SEFIN Date (11:50:00-03:00) - 60s = 11:49:00-03:00
        $this->assertSame('2026-12-03T11:49:00-03:00', $capturedDhEmis[1]);
    }
}
