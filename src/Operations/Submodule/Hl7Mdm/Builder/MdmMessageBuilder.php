<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Builder;

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtMessageBuilder;

final class MdmMessageBuilder
{
    public const FORMATS = ['TX','FT','MULTI','ED','HTML'];

    public function __construct(private readonly array $settings, private readonly array $identity) {}

    public static function esc(string $value): string
    {
        return strtr($value, ['\\'=>'\\E\\','|'=>'\\F\\','^'=>'\\S\\','~'=>'\\R\\','&'=>'\\T\\']);
    }

    private static function segment(string $name, array $fields): string
    {
        $result = array_fill(0,max(array_keys($fields))+1,'');
        $result[0]=$name;
        foreach ($fields as $i=>$value) { $result[$i]=(string)$value; }
        return implode('|',$result);
    }

    private static function stamp(?string $value): string
    {
        if (!$value || str_starts_with($value,'0000-00-00')) { return ''; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) { return str_replace('-','',$value); }
        $ts=strtotime($value);
        return $ts===false?'':date('YmdHis',$ts);
    }

    public function documentKey(int $id): string
    {
        return 'OE-NOTE-'.$id.'^'.self::esc($this->identity['authority'])
            . ($this->identity['oid']!==''?'^'.self::esc($this->identity['oid']).'^ISO':'');
    }

    /** Native HTML notes are rendered to text without joining adjacent paragraphs. */
    public static function content(string $body): array
    {
        $body=str_replace(["\r\n","\r"],"\n",$body);
        if (strpbrk($body,"\x00\x0b\x1c")!==false || !preg_match('//u',$body) || strlen($body)>512000) {
            throw new \DomainException('Invalid or oversized clinical note');
        }
        if (!preg_match('/<\\/?[a-z][a-z0-9]*\\b[^>]*>/i',$body)) {
            return [$body,nl2br(htmlspecialchars($body,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),false)];
        }
        $doc=new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$body.'</body></html>',
            LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
            throw new \DomainException('Unable to parse clinical note HTML');
        }
        $root=$doc->getElementsByTagName('body')->item(0);
        if (!$root) { throw new \DomainException('Unable to parse clinical note HTML'); }
        $allowed=['p','div','br','h1','h2','h3','h4','h5','h6','ul','ol','li','strong','b','em','i','u','s','span',
            'blockquote','pre','code','table','thead','tbody','tfoot','tr','td','th','hr','a','sup','sub'];
        $unsupported=['img','svg','object','embed','iframe','video','audio','canvas','input','script','style','link'];
        $walk=function (\DOMNode $n) use (&$walk,$allowed,$unsupported): array {
            if ($n instanceof \DOMText) {
                return [$n->nodeValue,htmlspecialchars($n->nodeValue,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')];
            }
            if (!($n instanceof \DOMElement)) { return ['','']; }
            $tag=strtolower($n->tagName);
            if (in_array($tag,$unsupported,true)) {
                throw new \DomainException('Embedded or active HTML content requires document review');
            }
            if ($tag==='br') { return ["\n",'<br>']; }
            if ($tag==='hr') { return ["\n---\n",'<hr>']; }
            $text='';$html='';
            foreach ($n->childNodes as $child) {
                [$t,$h]=$walk($child);$text.=$t;$html.=$h;
            }
            if ($tag==='li') { $text='- '.$text."\n"; }
            elseif (in_array($tag,['p','h1','h2','h3','h4','h5','h6','blockquote','pre'],true)) { $text.="\n\n"; }
            elseif (in_array($tag,['div','ul','ol','tr','table'],true)) { $text.="\n"; }
            elseif (in_array($tag,['td','th'],true)) { $text.="\t"; }
            // Drop attributes, including remote links, inline handlers and style.
            if (in_array($tag,$allowed,true)) { $html='<'.$tag.'>'.$html.'</'.$tag.'>'; }
            return [$text,$html];
        };
        [$text,$html]=$walk($root);
        return [rtrim(str_replace("\xc2\xa0",' ',$text),"\n"),$html];
    }

    /** Document type is a local IS code in TXA-2; the OBX CE has the readable label and mapped LOINC. */
    private static function code(array $note): string
    {
        $native=(string)$note['clinical_notes_type'];
        $title=(string)$note['note_title'];
        $codes=[];
        foreach (['note_codes','note_mapping'] as $field) {
            if (preg_match('/^LOINC:(\\d{1,7}-\\d)$/D',trim((string)($note[$field]??'')),$m)) { $codes[]=$m[1]; }
        }
        $codes=array_unique($codes);
        return count($codes)===1 ? self::esc(reset($codes)).'^'.self::esc($title).'^LN'
            : self::esc($native).'^'.self::esc($title).'^99OE';
    }

    public function build(array $episode,array $patient,array $note,string $event='T02',?array $location=null): string
    {
        $format=$this->settings['hl7_mdm_format'];
        $availability=$this->settings['hl7_mdm_availability'];
        if (!in_array($format,self::FORMATS,true) || !in_array($availability,['AV','UN'],true)
            || !in_array($event,['T02','T08'],true) || ($event==='T08' && $availability!=='UN')) {
            throw new \DomainException('Unsupported document lifecycle or content format');
        }
        if ((int)($note['authorized']??0)!==1 || (int)($note['activity']??0)!==1
            || empty($note['note_title']) || empty($note['clinical_notes_type']) || empty($note['id'])) {
            throw new \DomainException('Document is not active, authorized and typed');
        }
        [$plain,$html]=self::content((string)$note['description']);
        if (trim($plain)==='') { throw new \DomainException('Empty clinical note'); }
        $type=(string)$note['clinical_notes_type'];
        if (strlen($type)>30 || preg_match('/[\x00-\x1f]/',$type)) { throw new \DomainException('Invalid document type'); }
        $code=self::code($note);
        $sender=$this->identity['sender'];
        $common=new AdtMessageBuilder($this->settings['hl7_mdm_sending_app'],$sender,
            $this->settings['hl7_mdm_receiving_app'],$this->settings['hl7_mdm_receiving_facility'],
            $this->settings['hl7_mdm_processing_id'],$this->identity['authority'],$this->identity['oid']);
        $now=date('YmdHisO');
        $msh=implode('|',['MSH','^~\\&',self::esc($this->settings['hl7_mdm_sending_app']),self::esc($sender),
            self::esc($this->settings['hl7_mdm_receiving_app']),self::esc($this->settings['hl7_mdm_receiving_facility']),
            $now,'','MDM^'.$event.'^MDM_T02',bin2hex(random_bytes(10)),$this->settings['hl7_mdm_processing_id'],
            '2.5.1','','','','','','UNICODE UTF-8']);
        $author='';
        if (!empty($note['author_id'])) {
            $author=implode('^',array_replace(array_fill(0,13,''),[
                0=>self::esc((string)$note['author_id']),1=>self::esc((string)($note['author_lname']??'')),
                2=>self::esc((string)($note['author_fname']??'')),
                8=>self::esc($this->identity['authority']).($this->identity['oid']!==''?'&'.self::esc($this->identity['oid']).'&ISO':''),
                12=>'PRN']));
        }
        $segments=[$msh,self::segment('EVN',[1=>$event,2=>$now]),...$common->patientVisitSegments($episode,$patient,$location),
            self::segment('TXA',[1=>'1',2=>self::esc($type),3=>'TEXT',4=>self::stamp($note['date']??null),
                8=>self::stamp($note['last_updated']??null),9=>$author,12=>$this->documentKey((int)$note['id']),
                17=>'DO',19=>$availability])];
        $status=$availability==='UN'?'P':'F';
        $lines=explode("\n",$plain);
        $escaped=array_map(self::esc(...),$lines);
        if ($format==='MULTI') {
            if (count($lines)>1000) { throw new \DomainException('Too many document lines'); }
            foreach ($escaped as $i=>$line) {
                $segments[]=self::segment('OBX',[1=>$i+1,2=>'TX',3=>$code,4=>(string)($i+1),5=>$line,11=>$status]);
            }
        } else {
            $vt=match($format) {'FT'=>'FT','ED','HTML'=>'ED',default=>'TX'};
            $value=match($format) {
                'FT'=>implode('\\.br\\',$escaped),
                'ED'=>'^TEXT^plain^Base64^'.base64_encode($plain),
                'HTML'=>'^TEXT^html^Base64^'.base64_encode($html),
                default=>implode('~',$escaped)
            };
            $segments[]=self::segment('OBX',[1=>'1',2=>$vt,3=>$code,4=>'1',5=>$value,11=>$status]);
        }
        $message=implode("\r",$segments)."\r";
        if (strlen($message)>1048576 || strpbrk($message,"\x00\x0b\x1c")!==false) {
            throw new \DomainException('Invalid or oversized document message');
        }
        return $message;
    }
}
