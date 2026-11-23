variable "region" {
  type        = string
  default     = "ap-northeast-1"
  description = "Tokyo: independent of the ap-southeast-1 web stack."
}

variable "domain_name" {
  type    = string
  default = "status.bugsaymis.online"
}

variable "monitored_base_url" {
  type    = string
  default = "https://mis.crc.pshs.edu.ph"
}

variable "probe_secret_param" {
  type    = string
  default = "/crcmis/status/probe-secret"
}

variable "enable_cdn" {
  type        = bool
  default     = false
  description = "Step 1: false (creates the certificate, outputs the DNS validation record). Step 2: true after the validation CNAME is in Cloudflare."
}

variable "alert_email" {
  type        = string
  default     = ""
  description = "Email that receives alarm notifications (prober or aggregator failing). Empty = no notifications. AWS sends a confirmation mail to click once."
}
