<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Prembly KYC checks for forgotten-PIN reset (passport, DL image, or NIN+face).
 */
final class PinResetVerificationService
{
    public const METHOD_PASSPORT = 'passport';
    public const METHOD_DRIVERS_LICENSE = 'drivers_license';
    public const METHOD_NIN_FACE = 'nin_face';

    public function __construct(
        private ?PremblyVerificationService $prembly = null,
        private ?SendraKycNameMatcher $names = null,
        private ?SendraKycPhoneMatcher $phones = null,
    ) {
        $this->prembly = $prembly ?? new PremblyVerificationService();
        $this->names = $names ?? new SendraKycNameMatcher();
        $this->phones = $phones ?? new SendraKycPhoneMatcher();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, method?: string, api_name?: string, nin_digits?: string, record_phone?: string, full_name?: string}
     */
    public function verify(string $sendraPhoneDigits, array $input): array
    {
        if (!$this->prembly->isConfigured()) {
            return ['ok' => false, 'error' => 'Verification is temporarily unavailable. Try again later.'];
        }

        $fullName = trim((string) ($input['full_name'] ?? ''));
        $nin = preg_replace('/\D+/', '', (string) ($input['nin'] ?? '')) ?? '';
        $method = trim((string) ($input['method'] ?? ''));
        $dob = trim((string) ($input['dob'] ?? ''));

        if ($fullName === '' || str_word_count($fullName) < 2) {
            return ['ok' => false, 'error' => 'Enter your full name exactly as on your ID.'];
        }
        if (strlen($nin) !== 11) {
            return ['ok' => false, 'error' => 'NIN must be 11 digits.'];
        }
        if (!in_array($method, [
            self::METHOD_PASSPORT,
            self::METHOD_DRIVERS_LICENSE,
            self::METHOD_NIN_FACE,
        ], true)) {
            return ['ok' => false, 'error' => 'Choose a valid ID verification method.'];
        }

        $out = match ($method) {
            self::METHOD_PASSPORT => $this->verifyPassport($sendraPhoneDigits, $fullName, $nin, $dob, $input),
            self::METHOD_DRIVERS_LICENSE => $this->verifyDriversLicense($sendraPhoneDigits, $fullName, $nin, $dob, $input),
            default => $this->verifyNinFace($sendraPhoneDigits, $fullName, $nin, $input),
        };
        if (!empty($out['ok'])) {
            $out['nin_digits'] = $nin;
            $out['full_name'] = $fullName;
            if (!isset($out['record_phone'])) {
                $out['record_phone'] = '';
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, method?: string, api_name?: string}
     */
    private function verifyPassport(
        string $sendraPhone,
        string $fullName,
        string $nin,
        string $dob,
        array $input
    ): array {
        if (!$this->validDob($dob)) {
            return ['ok' => false, 'error' => 'Enter your date of birth (YYYY-MM-DD).'];
        }
        $passportNumber = strtoupper(trim((string) ($input['passport_number'] ?? '')));
        if ($passportNumber === '') {
            return ['ok' => false, 'error' => 'Enter your passport number.'];
        }

        // Confirm NIN name/phone first, then passport registry.
        $ninCheck = $this->lookupNin($nin);
        if (!$ninCheck['ok']) {
            return $ninCheck;
        }
        $nameCheck = $this->assertNameAndPhone(
            $sendraPhone,
            $fullName,
            $ninCheck['api_name'],
            $ninCheck['phone'],
            self::METHOD_PASSPORT,
            $nin
        );
        if (!$nameCheck['ok']) {
            return $nameCheck;
        }

        $res = $this->prembly->verifyNationalPassport($passportNumber, $nin, $dob);
        if (!$res['success']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Passport verification failed. Check details and try again.'];
        }
        $data = $res['data'];
        if (empty($data['status']) && ($data['response_code'] ?? '') !== '00') {
            return ['ok' => false, 'error' => (string) ($data['detail'] ?? 'Passport verification failed.')];
        }

        $holder = is_array($data['data'] ?? null) ? $data['data'] : $data;
        $apiName = trim(implode(' ', array_filter([
            trim((string) ($holder['first_name'] ?? '')),
            trim((string) ($holder['middle_name'] ?? '')),
            trim((string) ($holder['last_name'] ?? '')),
        ])));
        $recordPhone = trim((string) ($holder['mobile'] ?? $holder['phone'] ?? ''));

        if ($apiName !== '' && !$this->names->matches($apiName, $fullName)) {
            $this->logNameMismatch($sendraPhone, $fullName, $apiName, self::METHOD_PASSPORT . '_registry', $nin);

            return ['ok' => false, 'error' => 'The name on your passport does not match the name you entered.'];
        }
        if ($recordPhone !== '' && !$this->phones->matches($sendraPhone, $recordPhone)) {
            return ['ok' => false, 'error' => $this->phones->mismatchMessage()];
        }

        return [
            'ok' => true,
            'method' => self::METHOD_PASSPORT,
            'api_name' => $apiName !== '' ? $apiName : $ninCheck['api_name'],
            'record_phone' => $recordPhone !== '' ? $recordPhone : (string) ($ninCheck['phone'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, method?: string, api_name?: string}
     */
    private function verifyDriversLicense(
        string $sendraPhone,
        string $fullName,
        string $nin,
        string $dob,
        array $input
    ): array {
        if (!$this->validDob($dob)) {
            return ['ok' => false, 'error' => 'Enter your date of birth (YYYY-MM-DD).'];
        }
        $licenseNumber = strtoupper(trim((string) ($input['license_number'] ?? '')));
        if ($licenseNumber === '') {
            return ['ok' => false, 'error' => 'Enter your driver\'s license number.'];
        }
        $image = $this->normalizeImage((string) ($input['id_image'] ?? ''));
        if ($image === null) {
            return ['ok' => false, 'error' => 'Upload a clear photo of your driver\'s license.'];
        }

        $ninCheck = $this->lookupNin($nin);
        if (!$ninCheck['ok']) {
            return $ninCheck;
        }
        $nameCheck = $this->assertNameAndPhone(
            $sendraPhone,
            $fullName,
            $ninCheck['api_name'],
            $ninCheck['phone'],
            self::METHOD_DRIVERS_LICENSE,
            $nin
        );
        if (!$nameCheck['ok']) {
            return $nameCheck;
        }

        [$first, $last] = $this->splitName($fullName);
        $res = $this->prembly->verifyDriversLicenseImage($image, $licenseNumber, $first, $last, $dob);
        if (!$res['success']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Driver\'s license verification failed. Try again.'];
        }
        $data = $res['data'];
        if (empty($data['status']) && ($data['response_code'] ?? '') !== '00') {
            return ['ok' => false, 'error' => (string) ($data['detail'] ?? 'Driver\'s license verification failed.')];
        }

        $holder = is_array($data['data'] ?? null) ? $data['data'] : $data;
        $apiName = trim(implode(' ', array_filter([
            trim((string) ($holder['firstName'] ?? $holder['first_name'] ?? '')),
            trim((string) ($holder['middleName'] ?? $holder['middle_name'] ?? '')),
            trim((string) ($holder['lastName'] ?? $holder['last_name'] ?? '')),
        ])));
        if ($apiName !== '' && !$this->names->matches($apiName, $fullName)) {
            $this->logNameMismatch($sendraPhone, $fullName, $apiName, self::METHOD_DRIVERS_LICENSE . '_registry', $nin);

            return ['ok' => false, 'error' => 'The name on your driver\'s license does not match the name you entered.'];
        }

        return [
            'ok' => true,
            'method' => self::METHOD_DRIVERS_LICENSE,
            'api_name' => $apiName !== '' ? $apiName : $ninCheck['api_name'],
            'record_phone' => (string) ($ninCheck['phone'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, method?: string, api_name?: string, face_image_file?: string, nin_name_fallback?: bool}
     */
    private function verifyNinFace(string $sendraPhone, string $fullName, string $nin, array $input): array
    {
        $image = $this->normalizeImage((string) ($input['face_image'] ?? $input['id_image'] ?? ''));
        if ($image === null) {
            return ['ok' => false, 'error' => 'Take a clear selfie to verify your NIN.'];
        }

        // Anti-spoof first, then bind the live selfie to the NIMC photo for this NIN.
        $liveness = $this->prembly->verifyFaceLiveness($image);
        if (!$this->premblyOk($liveness) || !$this->livenessPassed($liveness['data'])) {
            return ['ok' => false, 'error' => 'Liveness check failed. Face the camera in good light and try again.'];
        }

        $res = $this->prembly->verifyNinWithFace($nin, $image);
        if (!$res['success']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'NIN face verification failed. Try again.'];
        }
        $data = $res['data'];
        if (empty($data['status']) && ($data['response_code'] ?? '') !== '00') {
            return ['ok' => false, 'error' => (string) ($data['detail'] ?? 'NIN face verification failed.')];
        }

        $face = is_array($data['face_data'] ?? null) ? $data['face_data'] : [];
        if (empty($face['status'])) {
            return ['ok' => false, 'error' => 'Face did not match your NIN photo. Try again in good lighting.'];
        }

        // Face matched — keep the selfie for support / future review.
        $faceFile = $this->storeFaceImage($sendraPhone, $image);

        $ninData = is_array($data['nin_data'] ?? null) ? $data['nin_data'] : (
            is_array($data['Nin_data'] ?? null) ? $data['Nin_data'] : []
        );
        $apiName = $this->extractNinName($ninData);
        $recordPhone = trim((string) ($ninData['telephoneno'] ?? $ninData['phone'] ?? $ninData['mobile'] ?? ''));

        $usedNinFallback = false;
        if ($apiName === '' || $recordPhone === '') {
            // nin_w_face often returns empty name fields; fall back to plain NIN registry.
            $ninCheck = $this->lookupNin($nin);
            if (!$ninCheck['ok']) {
                if ($apiName === '') {
                    return $ninCheck + [
                        'face_image_file' => $faceFile ?? '',
                        'nin_name_fallback' => true,
                    ];
                }
                // Name already present; keep going with empty phone if lookup fails.
            } else {
                if ($apiName === '') {
                    $apiName = (string) ($ninCheck['api_name'] ?? '');
                    $usedNinFallback = true;
                    error_log(sprintf(
                        'PIN_RESET_KYC nin_face empty_name_fallback phone=%s nin_last4=%s nin_name=%s face_file=%s',
                        $sendraPhone,
                        $this->ninLast4($nin),
                        $this->safeLogName($apiName),
                        $faceFile ?? '(none)'
                    ));
                }
                if ($recordPhone === '') {
                    $recordPhone = (string) ($ninCheck['phone'] ?? '');
                }
            }
        }

        $method = $usedNinFallback ? self::METHOD_NIN_FACE . '_fallback' : self::METHOD_NIN_FACE;
        if ($apiName === '' || !$this->names->matches($apiName, $fullName)) {
            $this->logNameMismatch($sendraPhone, $fullName, $apiName, $method, $nin);

            return [
                'ok' => false,
                'error' => 'The name you entered does not match the name on your NIN.',
                'face_image_file' => $faceFile ?? '',
                'nin_name_fallback' => $usedNinFallback,
            ];
        }

        // Live selfie already matched NIMC — waive WhatsApp↔NIN phone match (same as Tier 1 KYC).
        $phoneMatched = $recordPhone !== '' && $this->phones->matches($sendraPhone, $recordPhone);
        if (!$phoneMatched) {
            error_log(sprintf(
                'PIN_RESET_KYC nin_face phone waived phone=%s nin_last4=%s submitted_name=%s nin_name=%s nin_phone=%s',
                $sendraPhone,
                $this->ninLast4($nin),
                $this->safeLogName($fullName),
                $this->safeLogName($apiName),
                $this->phones->normalizeToNational10($recordPhone)
            ));
        }

        return [
            'ok' => true,
            'method' => self::METHOD_NIN_FACE,
            'api_name' => $apiName,
            'record_phone' => $recordPhone,
            'face_image_file' => $faceFile ?? '',
            'nin_name_fallback' => $usedNinFallback,
            'phone_waived' => !$phoneMatched,
        ];
    }

    /**
     * @param array{success: bool, data: array<string, mixed>} $premblyResult
     */
    private function premblyOk(array $premblyResult): bool
    {
        if (!$premblyResult['success']) {
            return false;
        }
        $data = $premblyResult['data'];

        return !empty($data['status']) || ($data['response_code'] ?? '') === '00';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function livenessPassed(array $data): bool
    {
        if (!empty($data['status'])) {
            $verification = is_array($data['verification'] ?? null) ? $data['verification'] : [];
            $status = strtoupper((string) ($verification['status'] ?? ''));

            return $status === '' || $status === 'VERIFIED';
        }

        return false;
    }

    /**
     * @param array<string, mixed> $ninData
     */
    private function extractNinName(array $ninData): string
    {
        $composed = trim(implode(' ', array_filter([
            trim((string) ($ninData['firstname'] ?? $ninData['first_name'] ?? $ninData['firstName'] ?? '')),
            trim((string) ($ninData['middlename'] ?? $ninData['middle_name'] ?? $ninData['middleName'] ?? '')),
            trim((string) ($ninData['surname'] ?? $ninData['last_name'] ?? $ninData['lastName'] ?? '')),
        ])));
        if ($composed !== '') {
            return $composed;
        }

        return trim((string) ($ninData['fullname'] ?? $ninData['full_name'] ?? $ninData['name'] ?? ''));
    }

    /**
     * Persist the live selfie under var/pin-reset-faces/{phone}/ for future reference.
     * Returns a path relative to that directory, or null on failure.
     */
    private function storeFaceImage(string $phone, string $image): ?string
    {
        $phoneDigits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($phoneDigits === '') {
            $phoneDigits = 'unknown';
        }

        $dir = dirname(__DIR__, 2) . '/var/pin-reset-faces/' . $phoneDigits;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            error_log('PIN_RESET_KYC face_store_mkdir_failed phone=' . $phoneDigits);

            return null;
        }

        $ext = 'jpg';
        $binary = null;
        if (preg_match('/^data:image\/(jpeg|jpg|png);base64,(.+)$/is', $image, $m)) {
            $ext = strtolower($m[1]) === 'png' ? 'png' : 'jpg';
            $binary = base64_decode($m[2], true);
        } elseif (preg_match('/^[A-Za-z0-9+\/=]+$/', $image) && strlen($image) > 100) {
            $binary = base64_decode($image, true);
        }

        if (!is_string($binary) || strlen($binary) < 100) {
            error_log('PIN_RESET_KYC face_store_decode_failed phone=' . $phoneDigits);

            return null;
        }
        if (strlen($binary) > 5_000_000) {
            error_log('PIN_RESET_KYC face_store_too_large phone=' . $phoneDigits);

            return null;
        }

        $name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $absolute = $dir . '/' . $name;
        if (file_put_contents($absolute, $binary) === false) {
            error_log('PIN_RESET_KYC face_store_write_failed phone=' . $phoneDigits);

            return null;
        }

        return $phoneDigits . '/' . $name;
    }

    /**
     * @return array{ok: bool, error?: string, api_name?: string, phone?: string}
     */
    private function lookupNin(string $nin): array
    {
        $res = $this->prembly->verifyNin($nin);
        if (!$res['success']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Could not verify NIN. Check the number and try again.'];
        }
        $data = $res['data'];
        if (empty($data['status']) && ($data['response_code'] ?? '') !== '00') {
            return ['ok' => false, 'error' => (string) ($data['detail'] ?? 'NIN verification failed.')];
        }

        $ninData = is_array($data['nin_data'] ?? null) ? $data['nin_data'] : (
            is_array($data['Nin_data'] ?? null) ? $data['Nin_data'] : (
                is_array($data['data'] ?? null) ? $data['data'] : []
            )
        );
        $apiName = $this->extractNinName($ninData);
        if ($apiName === '') {
            return ['ok' => false, 'error' => 'NIN verified but name could not be read. Contact support.'];
        }
        $phone = trim((string) ($ninData['telephoneno'] ?? $ninData['phone'] ?? $ninData['mobile'] ?? ''));

        return ['ok' => true, 'api_name' => $apiName, 'phone' => $phone];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    private function assertNameAndPhone(
        string $sendraPhone,
        string $fullName,
        string $apiName,
        string $recordPhone,
        string $method = '',
        string $nin = '',
    ): array {
        if ($apiName === '' || !$this->names->matches($apiName, $fullName)) {
            $this->logNameMismatch($sendraPhone, $fullName, $apiName, $method !== '' ? $method : 'nin', $nin);

            return ['ok' => false, 'error' => 'The name you entered does not match the name on your NIN.'];
        }
        if ($recordPhone === '' || !$this->phones->matches($sendraPhone, $recordPhone)) {
            error_log(sprintf(
                'PIN_RESET_KYC phone_mismatch phone=%s method=%s nin_last4=%s submitted_name=%s nin_name=%s nin_phone=%s',
                $sendraPhone,
                $method !== '' ? $method : 'nin',
                $this->ninLast4($nin),
                $this->safeLogName($fullName),
                $this->safeLogName($apiName),
                $this->phones->normalizeToNational10($recordPhone)
            ));

            return ['ok' => false, 'error' => $this->phones->mismatchMessage()];
        }

        return ['ok' => true];
    }

    private function logNameMismatch(
        string $sendraPhone,
        string $submittedName,
        string $recordName,
        string $method,
        string $nin = '',
    ): void {
        error_log(sprintf(
            'PIN_RESET_KYC name_mismatch phone=%s method=%s nin_last4=%s submitted_name=%s nin_name=%s',
            $sendraPhone,
            $method,
            $this->ninLast4($nin),
            $this->safeLogName($submittedName),
            $this->safeLogName($recordName !== '' ? $recordName : '(empty)')
        ));
    }

    private function safeLogName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        // Keep spaces/letters for support; strip control chars.
        $name = preg_replace('/[^\p{L}\p{N}\s\'.-]/u', '', $name) ?? '';

        return $name !== '' ? $name : '(empty)';
    }

    private function ninLast4(string $nin): string
    {
        $digits = preg_replace('/\D+/', '', $nin) ?? '';
        if (strlen($digits) < 4) {
            return '(none)';
        }

        return substr($digits, -4);
    }

    private function validDob(string $dob): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $dob));

        return checkdate($m, $d, $y) && $y >= 1920 && $y <= ((int) date('Y') - 16);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitName(string $fullName): array
    {
        $parts = preg_split('/\s+/', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return ['', ''];
        }
        if (count($parts) === 1) {
            return [$parts[0], $parts[0]];
        }

        return [$parts[0], $parts[count($parts) - 1]];
    }

    private function normalizeImage(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://')) {
            return $raw;
        }
        if (preg_match('/^data:image\/(jpeg|jpg|png);base64,/i', $raw)) {
            return $raw;
        }
        // bare base64
        if (preg_match('/^[A-Za-z0-9+\/=]+$/', $raw) && strlen($raw) > 100) {
            return 'data:image/jpeg;base64,' . $raw;
        }

        return null;
    }
}
