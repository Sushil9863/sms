<?php
class EsewaPayment {
    private $secretKey;
    private $productCode;
    private $baseUrl;
    
    public function __construct($isProduction = false) {
        if ($isProduction) {
            $this->baseUrl = 'https://epay.esewa.com.np';
            $this->productCode = 'YOUR_LIVE_MERCHANT_CODE';
            $this->secretKey = 'YOUR_LIVE_SECRET_KEY';
        } else {
            $this->baseUrl = 'https://rc-epay.esewa.com.np';
            $this->productCode = 'EPAYTEST';
            $this->secretKey = '8gBm/:&EnhH.1/q';
        }
    }
    
    /**
     * Generate signature for payment request
     */
    public function generateSignature($total_amount, $transaction_uuid, $product_code) {
        $message = "total_amount={$total_amount},transaction_uuid={$transaction_uuid},product_code={$product_code}";
        $hash = hash_hmac('sha256', $message, $this->secretKey, true);
        return base64_encode($hash);
    }
    
    /**
     * Verify signature from payment response
     */
    public function verifySignature($data) {
        if (!isset($data['signature'])) {
            return false;
        }
        
        $receivedSignature = $data['signature'];
        $message = "total_amount={$data['total_amount']},transaction_uuid={$data['transaction_uuid']},product_code={$data['product_code']}";
        $generatedSignature = base64_encode(hash_hmac('sha256', $message, $this->secretKey, true));
        
        return hash_equals($generatedSignature, $receivedSignature);
    }
    
    public function getProductCode() {
        return $this->productCode;
    }
    
    public function getBaseUrl() {
        return $this->baseUrl;
    }
}
?>