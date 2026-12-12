<?php
/** Validation shared by both treasurers. No payment or bank API is invoked. */
final class ClubFundEvidence {
    public static function input(array $post,string $key): string {
        $v=$post[$key]??'';
        if (!is_string($v)) throw new InvalidArgumentException('Invalid form value.');
        return trim($v);
    }
    public static function text(string $value,int $max,bool $optional=false): string {
        $value=trim($value);
        if ((!$optional && $value==='') || strlen($value)>$max || !preg_match('//u',$value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value)) throw new InvalidArgumentException('Enter the required text within the field length limit.');
        return $value;
    }
    public static function cents(string $amount,bool $allowZero=false): int {
        if (!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D',trim($amount),$m)) throw new InvalidArgumentException('Enter a valid amount with up to two decimal places.');
        $c=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        if (!$allowZero && $c===0) throw new InvalidArgumentException('Enter a positive amount.');
        return $c;
    }
    public static function decimal(int $cents): string { return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT); }
    public static function bankDate(string $date): string {
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if (!$d || $d->format('Y-m-d')!==$date || $date>date('Y-m-d') || $date<'1900-01-01') throw new InvalidArgumentException('Enter a valid bank date, not in the future.');
        return $date;
    }
    public static function reference(string $ref,bool $optional=false): string {
        $ref=self::text($ref,150,$optional);
        if ($ref!=='' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._\/-]{0,149}$/D',$ref)) throw new InvalidArgumentException('Use a bank or statement reference (letters, digits, spaces, dots, slash, underscore or hyphen).');
        return $ref;
    }
    public static function referenceKey(string $side,int $account,string $reference): string {
        // A statement reference is a human-entered identifier, not proof of authenticity.
        return hash('sha256',$side.':'.$account.':'.strtoupper(preg_replace('/\s+/','',trim($reference))));
    }
    public static function upload($file): array {
        if (!is_array($file) || ($file['error']??null)!==UPLOAD_ERR_OK || !is_string($file['tmp_name']??null) || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Attach a PDF, JPG or PNG evidence file (maximum 5 MB).');
        $size=filesize($file['tmp_name']);
        if (!$size || $size>5242880) throw new InvalidArgumentException('Evidence must be between 1 byte and 5 MB.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime,['application/pdf','image/jpeg','image/png'],true)) throw new InvalidArgumentException('Only PDF, JPG and PNG evidence files are accepted.');
        $data=file_get_contents($file['tmp_name']);
        if ($data===false || strlen($data)!==$size) throw new RuntimeException('Unable to read evidence file.');
        if (($mime==='application/pdf' && !str_starts_with($data,'%PDF-')) || ($mime==='image/png' && !str_starts_with($data,"\x89PNG\r\n\x1a\n")) || ($mime==='image/jpeg' && !str_starts_with($data,"\xFF\xD8\xFF"))) throw new InvalidArgumentException('The file content does not match its document type.');
        return ['mime'=>$mime,'size'=>$size,'hash'=>hash('sha256',$data),'data'=>$data];
    }
    public static function payment(array $post,array $files,?string $date=null): array {
        if (self::input($post,'payment_attested')!=='1') throw new InvalidArgumentException('Confirm that the payment was recorded from external bank evidence.');
        return ['amount'=>self::decimal(self::cents(self::input($post,'paid_amount'))), 'reference'=>self::reference(self::input($post,'bank_reference')), 'date'=>self::bankDate($date??self::input($post,'payment_date')), 'proof'=>self::upload($files['payment_evidence']??null)];
    }
}
