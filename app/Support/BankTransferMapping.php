<?php

namespace App\Support;

use App\Exports\PaymentBatchTransferSheetRenderer;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use Illuminate\Support\Collection;

/**
 * Deterministic mapping from PaymentGroup.bank_name to BCA Transfer Type,
 * SANDI BIC (Receiver Bank Cd), and canonical bank name for the
 * TARIKAN TRANSFER export.
 *
 * Synced against the official Swift Code sheet in resources/templates/drp/TARIKAN TRANSFER.xlsx.
 *
 * @see PaymentBatchTransferSheetRenderer
 */
final class BankTransferMapping
{
    /**
     * BCA is the debiting bank in this project.
     * Transfers TO BCA use internal transfer type "BCA".
     * Transfers TO other banks use "LLG" (Bank Indonesia clearing) or "RTG" (>= threshold).
     */
    public const TRANSFER_TYPE_BCA = 'BCA';

    public const TRANSFER_TYPE_LLG = 'LLG';

    /** "RTG" is the code used by the BCA transfer template Legend sheet. */
    public const TRANSFER_TYPE_RTGS = 'RTG';

    private const BCA_KEYS = ['BCA', 'BANK BCA', 'BANK CENTRAL ASIA', 'PT BANK CENTRAL ASIA'];

    /**
     * Known bank mappings: normalized_key => [sandi_bic, canonical_name].
     *
     * Keys are uppercase, trimmed bank names matching config/banks.php and common aliases.
     * BIC codes follow the authoritative Swift Code table in TARIKAN TRANSFER.xlsx.
     */
    private const MAPPINGS = [
        // BCA
        'BCA' => ['CENAIDJA', 'PT BANK CENTRAL ASIA TBK'],
        'BANK BCA' => ['CENAIDJA', 'PT BANK CENTRAL ASIA TBK'],
        'BANK CENTRAL ASIA' => ['CENAIDJA', 'PT BANK CENTRAL ASIA TBK'],
        'PT BANK CENTRAL ASIA' => ['CENAIDJA', 'PT BANK CENTRAL ASIA TBK'],
        'BCA SYARIAH' => ['SYCAIDJ1', 'PT. BANK BCA SYARIAH'],
        'BANK BCA SYARIAH' => ['SYCAIDJ1', 'PT. BANK BCA SYARIAH'],
        'BLU BY BCA DIGITAL' => ['BBLUIDJAXXX', 'PT. BANK DIGITAL BCA'],
        'BANK DIGITAL BCA' => ['BBLUIDJAXXX', 'PT. BANK DIGITAL BCA'],
        'BCA DIGITAL' => ['BBLUIDJAXXX', 'PT. BANK DIGITAL BCA'],

        // Major National & State-Owned Banks
        'MANDIRI' => ['BMRIIDJA', 'PT BANK MANDIRI (PERSERO) TBK'],
        'BANK MANDIRI' => ['BMRIIDJA', 'PT BANK MANDIRI (PERSERO) TBK'],
        'BANK MANDIRI TASPEN' => ['SIHBIDJ1', 'PT. BANK MANDIRI TASPEN'],
        'BNI' => ['BNINIDJA', 'PT BANK NEGARA INDONESIA (PERSERO) TBK'],
        'BANK BNI' => ['BNINIDJA', 'PT BANK NEGARA INDONESIA (PERSERO) TBK'],
        'BANK NEGARA INDONESIA' => ['BNINIDJA', 'PT BANK NEGARA INDONESIA (PERSERO) TBK'],
        'BRI' => ['BRINIDJA', 'PT BANK RAKYAT INDONESIA (PERSERO) TBK'],
        'BANK BRI' => ['BRINIDJA', 'PT BANK RAKYAT INDONESIA (PERSERO) TBK'],
        'BANK RAKYAT INDONESIA' => ['BRINIDJA', 'PT BANK RAKYAT INDONESIA (PERSERO) TBK'],
        'BTN' => ['BTANIDJA', 'PT BANK TABUNGAN NEGARA (PERSERO) TBK'],
        'BANK BTN' => ['BTANIDJA', 'PT BANK TABUNGAN NEGARA (PERSERO) TBK'],
        'BANK TABUNGAN NEGARA' => ['BTANIDJA', 'PT BANK TABUNGAN NEGARA (PERSERO) TBK'],
        'BTN UUS' => ['SYBTIDJ1', 'PT. BANK TABUNGAN NEGARA (PERSERO) UNIT USAHA SYARIAH'],
        'BSI' => ['BSMDIDJA', 'PT BANK SYARIAH INDONESIA TBK'],
        'BANK BSI' => ['BSMDIDJA', 'PT BANK SYARIAH INDONESIA TBK'],
        'BANK SYARIAH INDONESIA' => ['BSMDIDJA', 'PT BANK SYARIAH INDONESIA TBK'],

        // Major Private & Foreign Banks
        'CIMB NIAGA' => ['BNIAIDJA', 'PT BANK CIMB NIAGA TBK'],
        'BANK CIMB NIAGA' => ['BNIAIDJA', 'PT BANK CIMB NIAGA TBK'],
        'BANK CIMB' => ['BNIAIDJA', 'PT BANK CIMB NIAGA TBK'],
        'CIMB NIAGA SYARIAH' => ['SYNAIDJ1', 'PT. BANK CIMB NIAGA TBK - UNIT USAHA SYARIAH'],
        'BANK CIMB NIAGA UUS' => ['SYNAIDJ1', 'PT. BANK CIMB NIAGA TBK - UNIT USAHA SYARIAH'],
        'DANAMON' => ['BDINIDJA', 'PT BANK DANAMON INDONESIA TBK'],
        'BANK DANAMON' => ['BDINIDJA', 'PT BANK DANAMON INDONESIA TBK'],
        'DANAMON SYARIAH' => ['SYBDIDJ1', 'PT. BANK DANAMON INDONESIA UNIT USAHA SYARIAH'],
        'BANK DANAMON UUS' => ['SYBDIDJ1', 'PT. BANK DANAMON INDONESIA UNIT USAHA SYARIAH'],
        'PERMATA' => ['BBBAIDJA', 'PT BANK PERMATA TBK'],
        'BANK PERMATA' => ['BBBAIDJA', 'PT BANK PERMATA TBK'],
        'PERMATA BANK' => ['BBBAIDJA', 'PT BANK PERMATA TBK'],
        'PERMATA BANK SYARIAH' => ['SYBBIDJ1', 'PT. BANK PERMATA, TBK UNIT USAHA SYARIAH'],
        'BANK PERMATA UUS' => ['SYBBIDJ1', 'PT. BANK PERMATA, TBK UNIT USAHA SYARIAH'],
        'PANIN' => ['PINBIDJA', 'PT BANK PAN INDONESIA TBK'],
        'BANK PANIN' => ['PINBIDJA', 'PT BANK PAN INDONESIA TBK'],
        'PANIN BANK' => ['PINBIDJA', 'PT BANK PAN INDONESIA TBK'],
        'PANIN DUBAI SYARIAH BANK' => ['ARFAIDJ1', 'PT. BANK PANIN DUBAI SYARIAH'],
        'BANK PANIN DUBAI SYARIAH' => ['ARFAIDJ1', 'PT. BANK PANIN DUBAI SYARIAH'],
        'OCBC NISP' => ['NISPIDJA', 'PT BANK OCBC NISP TBK'],
        'BANK OCBC NISP' => ['NISPIDJA', 'PT BANK OCBC NISP TBK'],
        'OCBC SYARIAH' => ['SYONIDJ1', 'PT. BANK OCBC NISP TBK - UNIT USAHA SYARIAH'],
        'BANK OCBC NISP - UUS' => ['SYONIDJ1', 'PT. BANK OCBC NISP TBK - UNIT USAHA SYARIAH'],
        'MAYBANK' => ['IBBKIDJA', 'PT BANK MAYBANK INDONESIA TBK'],
        'BANK MAYBANK' => ['IBBKIDJA', 'PT BANK MAYBANK INDONESIA TBK'],
        'MAYBANK INDONESIA' => ['IBBKIDJA', 'PT BANK MAYBANK INDONESIA TBK'],
        'MAYBANK SYARIAH' => ['SYBKIDJ1', 'PT. BANK MAYBANK INDONESIA TBK UNIT USAHA SYARIAH'],
        'BANK MAYBANK UUS' => ['SYBKIDJ1', 'PT. BANK MAYBANK INDONESIA TBK UNIT USAHA SYARIAH'],
        'MEGA' => ['MEGAIDJA', 'PT BANK MEGA TBK'],
        'BANK MEGA' => ['MEGAIDJA', 'PT BANK MEGA TBK'],
        'BANK MEGA SYARIAH' => ['BUTGIDJ1', 'PT. BANK MEGA SYARIAH'],
        'SINARMAS' => ['SBJKIDJA', 'PT BANK SINARMAS TBK'],
        'BANK SINARMAS' => ['SBJKIDJA', 'PT BANK SINARMAS TBK'],
        'BANK NANO SYARIAH' => ['NANOIDJ1', 'PT. BANK NANO SYARIAH'],
        'BUKOPIN' => ['BBUKIDJA', 'PT BANK KB BUKOPIN TBK'],
        'BANK BUKOPIN' => ['BBUKIDJA', 'PT BANK KB BUKOPIN TBK'],
        'KB BANK' => ['BBUKIDJA', 'PT BANK KB BUKOPIN TBK'],
        'KB BUKOPIN' => ['BBUKIDJA', 'PT BANK KB BUKOPIN TBK'],
        'KB BANK SYARIAH' => ['SDOBIDJ1', 'PT. BANK KB BUKOPIN SYARIAH'],
        'BANK KB BUKOPIN SYARIAH' => ['SDOBIDJ1', 'PT. BANK KB BUKOPIN SYARIAH'],
        'MUAMALAT' => ['MUABIDJA', 'PT BANK MUAMALAT INDONESIA TBK'],
        'BANK MUAMALAT' => ['MUABIDJA', 'PT BANK MUAMALAT INDONESIA TBK'],
        'JENIUS' => ['SUNIIDJA', 'PT BANK SMBC INDONESIA TBK'],
        'BTPN' => ['SUNIIDJA', 'PT BANK SMBC INDONESIA TBK'],
        'BANK BTPN' => ['SUNIIDJA', 'PT BANK SMBC INDONESIA TBK'],
        'BANK SMBC INDONESIA' => ['SUNIIDJA', 'PT BANK SMBC INDONESIA TBK'],
        'BANK SMBC' => ['SUNIIDJA', 'PT BANK SMBC INDONESIA TBK'],
        'BTPN SYARIAH' => ['PUBAIDJ1', 'PT. BANK BTPN SYARIAH'],
        'BANK BTPN SYARIAH' => ['PUBAIDJ1', 'PT. BANK BTPN SYARIAH'],

        // Digital & Commercial Banks
        'JAGO' => ['JAGBIDJA', 'PT. BANK JAGO TBK'],
        'BANK JAGO' => ['JAGBIDJA', 'PT. BANK JAGO TBK'],
        'BANK JAGO SYARIAH' => ['SYATIDJ1', 'PT. BANK JAGO TBK UNIT USAHA SYARIAH'],
        'BANK JAGO UUS' => ['SYATIDJ1', 'PT. BANK JAGO TBK UNIT USAHA SYARIAH'],
        'SEABANK' => ['SSPIIDJA', 'PT. BANK SEABANK INDONESIA'],
        'BANK SEABANK' => ['SSPIIDJA', 'PT. BANK SEABANK INDONESIA'],
        'BANK NEO COMMERCE' => ['YUDBIDJ1', 'PT. BANK NEO COMMERCE, TBK'],
        'NEO COMMERCE' => ['YUDBIDJ1', 'PT. BANK NEO COMMERCE, TBK'],
        'ALLO BANK' => ['HRDAIDJ1', 'PT. ALLO BANK INDONESIA'],
        'BANK ALLO' => ['HRDAIDJ1', 'PT. ALLO BANK INDONESIA'],
        'SUPERBANK' => ['FAMAIDJ1', 'PT. SUPER BANK INDONESIA'],
        'SUPER BANK' => ['FAMAIDJ1', 'PT. SUPER BANK INDONESIA'],
        'KROM BANK' => ['BUSTIDJ1', 'PT. KROM BANK INDONESIA'],
        'BANK SAQU' => ['JSABIDJ1', 'PT. BANK JASA JAKARTA'],
        'BANK JASA JAKARTA' => ['JSABIDJ1', 'PT. BANK JASA JAKARTA'],
        'BANK ALADIN SYARIAH' => ['NETBIDJA', 'PT. BANK ALADIN SYARIAH'],
        'AMAR BANK' => ['LOMAIDJ1', 'PT. BANK AMAR INDONESIA'],
        'BANK AMAR' => ['LOMAIDJ1', 'PT. BANK AMAR INDONESIA'],
        'BANK RAYA' => ['AGTBIDJA', 'PT. BANK RAYA INDONESIA, TBK'],
        'HIBANK' => ['MAYOIDJA', 'PT. BANK HIBANK INDONESIA'],
        'BANK HIBANK' => ['MAYOIDJA', 'PT. BANK HIBANK INDONESIA'],
        'OK BANK' => ['LMANIDJ1', 'PT. BANK OKE INDONESIA'],
        'BANK OKE' => ['LMANIDJ1', 'PT. BANK OKE INDONESIA'],
        'ARTHA GRAHA' => ['ARTGIDJA', 'PT. BANK ARTHA GRAHA INTERNASIONAL, TBK'],
        'BANK ARTHA GRAHA' => ['ARTGIDJA', 'PT. BANK ARTHA GRAHA INTERNASIONAL, TBK'],
        'BAG INTERNASIONAL' => ['ARTGIDJA', 'PT. BANK ARTHA GRAHA INTERNASIONAL, TBK'],
        'BANK BUMI ARTA' => ['BBAIIDJA', 'PT. BANK BUMI ARTA'],
        'BANK CAPITAL' => ['BCIAIDJA', 'PT BANK CAPITAL INDONESIA'],
        'BANK GANESHA' => ['GNESIDJA', 'PT. BANK GANESHA'],
        'BANK INA' => ['IAPTIDJA', 'PT. BANK INA PERDANA'],
        'BANK INDEX' => ['BIDXIDJA', 'BANK INDEX SELINDO'],
        'BANK MAS' => ['BMSEIDJA', 'PT. BANK MULTI ARTA SENTOSA'],
        'BANK MASPION INDONESIA' => ['MASDIDJ1', 'PT. BANK MASPION'],
        'BANK MASPION' => ['MASDIDJ1', 'PT. BANK MASPION'],
        'BANK MAYAPADA' => ['MAYAIDJA', 'PT. BANK MAYAPADA TBK'],
        'BANK MESTIKA' => ['MEDHIDS1', 'PT. BANK MESTIKA DHARMA'],
        'BANK SAHABAT SAMPOERNA' => ['SAHMIDJA', 'PT. BANK SAHABAT SAMPOERNA'],
        'BANK SAMPOERNA' => ['SAHMIDJA', 'PT. BANK SAHABAT SAMPOERNA'],
        'BANK VICTORIA' => ['VICTIDJ1', 'PT. BANK VICTORIA INTERNATIONAL'],
        'BANK VICTORIA SYARIAH' => ['SWAGIDJ1', 'PT. BANK VICTORIA SYARIAH'],
        'MNC BANK' => ['BUMIIDJA', 'PT. BANK MNC INTERNASIONAL, TBK'],
        'NOBU BANK' => ['LFIBIDJ1', 'PT. BANK NATIONALNOBU'],
        'BANK NATIONALNOBU' => ['LFIBIDJ1', 'PT. BANK NATIONALNOBU'],
        'CCB INDONESIA' => ['MCORIDJA', 'PT. BANK CHINA CONSTRUCTION BANK INDONESIA, TBK'],
        'IBK BANK INDONESIA' => ['IBKOIDJA', 'PT. BANK IBK INDONESIA'],
        'BANK IBK' => ['IBKOIDJA', 'PT. BANK IBK INDONESIA'],
        'J TRUST BANK' => ['CICTIDJA', 'PT. BANK JTRUST INDONESIA, TBK'],
        'BANK JTRUST' => ['CICTIDJA', 'PT. BANK JTRUST INDONESIA, TBK'],
        'KEB HANA BANK' => ['HNBNIDJA', 'PT. BANK KEB HANA INDONESIA'],
        'BANK KEB HANA' => ['HNBNIDJA', 'PT. BANK KEB HANA INDONESIA'],
        'QNB INDONESIA' => ['AWANIDJA', 'PT. BANK QNB INDONESIA, TBK'],
        'BANK QNB' => ['AWANIDJA', 'PT. BANK QNB INDONESIA, TBK'],
        'SBI INDONESIA' => ['IDMOIDJ1', 'PT. BANK SBI INDONESIA'],
        'BANK SBI' => ['IDMOIDJ1', 'PT. BANK SBI INDONESIA'],
        'SHINHAN BANK INDONESIA' => ['MEEKIDJ1', 'PT. BANK SHINHAN INDONESIA'],
        'BANK WOORI SAUDARA' => ['BSDRIDJA', 'PT. BANK WOORI SAUDARA INDONESIA 1906, TBK'],
        'BANK CTBC INDONESIA' => ['CTCBIDJA', 'PT. BANK CTBC INDONESIA'],
        'CTBC INDONESIA' => ['CTCBIDJA', 'PT. BANK CTBC INDONESIA'],
        'BANK ICBC INDONESIA' => ['ICBKIDJA', 'PT. BANK ICBC INDONESIA'],
        'BANK ICBC' => ['ICBKIDJA', 'PT. BANK ICBC INDONESIA'],
        'BANK MIZUHO' => ['MHCCIDJA', 'PT. BANK MIZUHO INDONESIA'],
        'BANK RESONA PERDANIA' => ['BPIAIDJA', 'PT. BANK RESONA PERDANIA'],
        'ANZ INDONESIA' => ['ANZBIDJX', 'PT. BANK ANZ INDONESIA'],
        'BNP PARIBAS' => ['BNPAIDJA', 'PT. BANK BNP PARIBAS INDONESIA'],
        'BANK OF AMERICA' => ['BOFAID2X', 'BANK OF AMERICA NA'],
        'BANK OF CHINA' => ['BKCHIDJA', 'BANK OF CHINA (HONG KONG) LIMITED'],
        'CITIBANK' => ['CITIIDJX', 'CITIBANK, NA'],
        'DBS' => ['DBSBIDJA', 'PT. BANK DBS INDONESIA'],
        'BANK DBS' => ['DBSBIDJA', 'PT. BANK DBS INDONESIA'],
        'DEUTSCHE BANK' => ['DEUTIDJA', 'DEUTSCHE BANK AG'],
        'HSBC INDONESIA' => ['HSBCIDJA', 'PT. BANK HSBC INDONESIA'],
        'BANK HSBC INDONESIA' => ['HSBCIDJA', 'PT. BANK HSBC INDONESIA'],
        'HSBC' => ['HSBCIDJA', 'PT. BANK HSBC INDONESIA'],
        'J.P MORGAN INDONESIA' => ['CHASIDJX', 'KC JPMORGAN CHASE BANK, N.A'],
        'JPMORGAN BANK' => ['CHASIDJX', 'KC JPMORGAN CHASE BANK, N.A'],
        'MUFG BANK' => ['BOTKIDJX', 'MUFG BANK, LTD'],
        'STANDARD CHARTERED' => ['SCBLIDJX', 'STANDARD CHARTERED BANK'],
        'UOB INDONESIA' => ['BBIJIDJA', 'PT. BANK UOB INDONESIA'],
        'UOB' => ['BBIJIDJA', 'PT. BANK UOB INDONESIA'],

        // Regional Development Banks (BPD)
        'DKI' => ['BDKIIDJ1', 'PT. BANK DKI'],
        'BANK DKI' => ['BDKIIDJ1', 'PT. BANK DKI'],
        'BANK DKI SYARIAH' => ['SYDKIDJ1', 'PT. BANK DKI UNIT USAHA SYARIAH'],
        'BANK DKI UUS' => ['SYDKIDJ1', 'PT. BANK DKI UNIT USAHA SYARIAH'],
        'BANK BJB' => ['PDJBIDJA', 'PT. BANK PEMBANGUNAN DAERAH JABAR DAN BANTEN'],
        'BANK JABAR' => ['PDJBIDJA', 'PT. BANK PEMBANGUNAN DAERAH JABAR DAN BANTEN'],
        'BJB' => ['PDJBIDJA', 'PT. BANK PEMBANGUNAN DAERAH JABAR DAN BANTEN'],
        'BANK BJB SYARIAH' => ['SYJBIDJ1', 'PT. BANK JABAR BANTEN SYARIAH'],
        'BANK JABAR SYARIAH' => ['SYJBIDJ1', 'PT. BANK JABAR BANTEN SYARIAH'],
        'BANK JATENG' => ['PDJGIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JAWA TENGAH'],
        'BANK JATENG SYARIAH' => ['SYJGIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JATENG UNIT USAHA SYARIAH'],
        'BANK JATENG UUS' => ['SYJGIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JATENG UNIT USAHA SYARIAH'],
        'JATIM' => ['PDJTIDJ1', 'PT BPD JAWA TIMUR TBK'],
        'BANK JATIM' => ['PDJTIDJ1', 'PT BPD JAWA TIMUR TBK'],
        'BANK JATIM SYARIAH' => ['SYJTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JATIM - UNIT USAHA SYARIAH'],
        'BANK JATIM - UUS' => ['SYJTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JATIM - UNIT USAHA SYARIAH'],
        'BANK ACEH' => ['SYACIDJ1', 'PT. BANK ACEH SYARIAH'],
        'BANK ACEH SYARIAH' => ['SYACIDJ1', 'PT. BANK ACEH SYARIAH'],
        'BANK BANTEN' => ['PDBBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH BANTEN'],
        'BPD BANTEN' => ['PDBBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH BANTEN'],
        'BANK BENGKULU' => ['PDBKIDJ1', 'PT. BPD BENGKULU'],
        'BPD BENGKULU' => ['PDBKIDJ1', 'PT. BPD BENGKULU'],
        'BPD BALI' => ['ABALIDBS', 'PT. BANK PEMBANGUNAN DAERAH BALI'],
        'BPD DIY' => ['PDYKIDJ1', 'PT. BANK PEMBANGUNAN DAERAH DIY'],
        'BANK BPD DIY' => ['PDYKIDJ1', 'PT. BANK PEMBANGUNAN DAERAH DIY'],
        'BPD DIY SYARIAH' => ['SYYKIDJ1', 'PT. BANK PEMBANGUNAN DAERAH DIY UNIT USAHA SYARIAH'],
        'BANK BPD DIY UUS' => ['SYYKIDJ1', 'PT. BANK PEMBANGUNAN DAERAH DIY UNIT USAHA SYARIAH'],
        'BANK JAMBI' => ['PDJMIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JAMBI'],
        'BPD JAMBI' => ['PDJMIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JAMBI'],
        'BANK JAMBI SYARIAH' => ['SYJMIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JAMBI UUS'],
        'BPD JAMBI UUS' => ['SYJMIDJ1', 'PT. BANK PEMBANGUNAN DAERAH JAMBI UUS'],
        'BANK KALBAR' => ['PDKBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALBAR'],
        'BPD KALBAR' => ['PDKBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALBAR'],
        'BANK KALBAR SYARIAH' => ['SYKBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALBAR UUS'],
        'BPD KALBAR UUS' => ['SYKBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALBAR UUS'],
        'BANK KALSEL' => ['PDKSIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALSEL'],
        'BPD KALSEL' => ['PDKSIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALSEL'],
        'BANK KALSEL SYARIAH' => ['SYKSIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALSEL - UNIT USAHA SYARIAH'],
        'BPD KALSEL UUS' => ['SYKSIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALSEL - UNIT USAHA SYARIAH'],
        'BANK KALTENG' => ['PDKGIDJ1', 'PT. BPD KALIMANTAN TENGAH'],
        'BPD KALTENG' => ['PDKGIDJ1', 'PT. BPD KALIMANTAN TENGAH'],
        'BANKALTIMTARA' => ['PDKTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALTIM DAN KALTARA'],
        'BPD KALTIMTARA' => ['PDKTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALTIM DAN KALTARA'],
        'BANKALTIM SYARIAH' => ['SYKTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALTIM DAN KALTARA-UNIT SYARIAH'],
        'BPD KALTIMTARA UUS' => ['SYKTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH KALTIM DAN KALTARA-UNIT SYARIAH'],
        'BANK LAMPUNG' => ['PDLPIDJ1', 'PT. BANK PEMBANGUNAN DAERAH LAMPUNG'],
        'BANK MALUKU MALUT' => ['PDMLIDJ1', 'PT. BANK PEMBANGUNAN DAERAH MALUKU'],
        'BANK MALUKU' => ['PDMLIDJ1', 'PT. BANK PEMBANGUNAN DAERAH MALUKU'],
        'BANK NAGARI' => ['PDSBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH SUMATERA BARAT'],
        'BANK NAGARI SYARIAH' => ['SYSBIDJ1', 'PT. BANK NAGARI - UNIT USAHA SYARIAH'],
        'BANK NAGARI - UUS' => ['SYSBIDJ1', 'PT. BANK NAGARI - UNIT USAHA SYARIAH'],
        'BANK NTB SYARIAH' => ['PDNBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH NTB SYARIAH'],
        'BPD NTB SYARIAH' => ['PDNBIDJ1', 'PT. BANK PEMBANGUNAN DAERAH NTB SYARIAH'],
        'BANK NTT' => ['PDNTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH NTT'],
        'BPD NTT' => ['PDNTIDJ1', 'PT. BANK PEMBANGUNAN DAERAH NTT'],
        'BANK PAPUA' => ['PDIJIDJ1', 'PT. BANK PEMBANGUNAN DAERAH PAPUA'],
        'BPD PAPUA' => ['PDIJIDJ1', 'PT. BANK PEMBANGUNAN DAERAH PAPUA'],
        'BANK RIAU KEPRI' => ['PDRIIDJA', 'PT. BANK PEMBANGUNAN DAERAH RIAU KEPRI SYARIAH'],
        'BRK SYARIAH' => ['PDRIIDJA', 'PT. BANK PEMBANGUNAN DAERAH RIAU KEPRI SYARIAH'],
        'BPD RIAU KEPRI SYARIAH' => ['PDRIIDJA', 'PT. BANK PEMBANGUNAN DAERAH RIAU KEPRI SYARIAH'],
        'BANK SULSELBAR' => ['PDWSIDJ1', 'PT. BANK SULSELBAR'],
        'BANK SULSELBAR SYARIAH' => ['SYWSIDJ1', 'PT. BANK SULSELBAR UNIT USAHA SYARIAH'],
        'BANK SULSELBAR UUS' => ['SYWSIDJ1', 'PT. BANK SULSELBAR UNIT USAHA SYARIAH'],
        'BANK SULTENG' => ['PDWGIDJ1', 'PT. BPD SULAWESI TENGAH'],
        'BPD SULTENG' => ['PDWGIDJ1', 'PT. BPD SULAWESI TENGAH'],
        'BANK SULTRA' => ['PDWRIDJ1', 'PT. BPD SULAWESI TENGGARA'],
        'BPD SULTRA' => ['PDWRIDJ1', 'PT. BPD SULAWESI TENGGARA'],
        'BANK SULUTGO' => ['PDWUIDJ1', 'PT. BANK PEMBANGUNAN DAERAH SULUT'],
        'BPD SULUT' => ['PDWUIDJ1', 'PT. BANK PEMBANGUNAN DAERAH SULUT'],
        'BANK SUMSEL BABEL' => ['BSSPIDSP', 'PT. BPD SUMSEL DAN BABEL'],
        'BPD SUMSEL BABEL' => ['BSSPIDSP', 'PT. BPD SUMSEL DAN BABEL'],
        'BANK SUMSEL BABEL SYARIAH' => ['SYSSIDJ1', 'PT. BPD SUMSEL DAN BABEL UNIT USAHA SYARIAH'],
        'BPD SUMSEL BABEL UUS' => ['SYSSIDJ1', 'PT. BPD SUMSEL DAN BABEL UNIT USAHA SYARIAH'],
        'BANK SUMUT' => ['PDSUIDJ1', 'PT. BANK PEMBANGUNAN DAERAH SUMUT'],
        'BANK SUMUT SYARIAH' => ['SYSUIDJ1', 'PT. BANK PEMBANGUNAN DAERAH SUMUT UUS'],
        'BPD SUMUT UUS' => ['SYSUIDJ1', 'PT. BANK PEMBANGUNAN DAERAH SUMUT UUS'],
    ];

    /**
     * Resolve a PaymentGroup.bank_name to its transfer metadata.
     *
     * @return array{transfer_type: string, sandi_bic: string, bank_name: string}|null
     */
    public static function resolve(string $bankName): ?array
    {
        $normalized = self::normalize($bankName);

        if (! isset(self::MAPPINGS[$normalized])) {
            return null;
        }

        [$sandiBic, $canonicalName] = self::MAPPINGS[$normalized];

        return [
            'transfer_type' => self::isBca($bankName) ? self::TRANSFER_TYPE_BCA : self::TRANSFER_TYPE_LLG,
            'sandi_bic' => $sandiBic,
            'bank_name' => $canonicalName,
        ];
    }

    /**
     * Single source of truth for "is this a BCA account" (fee default and export type).
     */
    public static function isBca(string $bankName): bool
    {
        return in_array(self::normalize($bankName), self::BCA_KEYS, true);
    }

    /**
     * Transfer type for a payment group. The basis is the group SUBTOTAL, not the net amount:
     * the default fee depends on the type, so using net would make the two depend on each other.
     * Non-BCA transfers above the SKNBI/LLG per-transaction limit must go through RTGS.
     */
    public static function transferType(string $bankName, string|int|float|null $subtotal, ?string $llgMaxAmount = null): string
    {
        if (self::isBca($bankName)) {
            return self::TRANSFER_TYPE_BCA;
        }

        $limit = $llgMaxAmount ?? (string) config('finance.bank_transfer.llg_max_amount', '1000000000.00');

        return Money::compare($subtotal, $limit) > 0 ? self::TRANSFER_TYPE_RTGS : self::TRANSFER_TYPE_LLG;
    }

    /**
     * Normalize a bank name for case-insensitive, whitespace-tolerant lookup.
     * Strips parenthetical branch suffixes like "BCA (KCU Karawang)".
     */
    public static function normalize(string $bankName): string
    {
        $normalized = strtoupper(preg_replace('/\s+/', ' ', trim($bankName)) ?? '');

        return preg_replace('/\s*\(.*\)$/', '', $normalized) ?: $normalized;
    }

    /**
     * Validate all active groups in a collection of PaymentBatches.
     * Supports both DRP Supplier (LocalInvoice) and DRP Claim (GaClaim) batches.
     *
     * @param  Collection<int, PaymentBatch>  $batches
     * @return list<array{batch_number: string, group_id: int, bank_name: string}>
     */
    public static function validateBatches(Collection $batches): array
    {
        $failures = [];

        foreach ($batches as $batch) {
            foreach ($batch->groups as $group) {
                if ($group->status === PaymentGroup::STATUS_CANCELLED) {
                    continue;
                }

                $hasActiveItems = $group->items->contains(
                    fn (PaymentItem $item) => $item->status === PaymentItem::STATUS_ACTIVE
                        && in_array($item->payable_type, [LocalInvoice::class, GaClaim::class], true)
                );

                if (! $hasActiveItems) {
                    continue;
                }

                if (self::resolve((string) $group->bank_name) === null) {
                    $failures[] = [
                        'batch_number' => $batch->batch_number,
                        'group_id' => $group->id,
                        'bank_name' => (string) $group->bank_name,
                    ];
                }
            }
        }

        return $failures;
    }
}
