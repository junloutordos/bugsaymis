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

variable "monitoring_enabled" {
  type        = bool
  default     = false
  description = "Run the prober and aggregator every minute. Keep false until the MIS probe routes are deployed and the Cloudflare WAF rule exists."
}

variable "mis_task_role_name" {
  type        = string
  default     = "crcmisECSTaskRole"
  description = "Existing ECS task role of the production MIS; receives a small StatusPageAccess inline policy."
}

variable "deploy_repo" {
  type        = string
  default     = "junloutordos/bugsaymis"
  description = "Repository (owner/name) whose main branch may deploy the status site through OIDC."
}

variable "create_oidc_provider" {
  type        = bool
  default     = true
  description = "Create the account-wide OIDC provider for CI. Set false if one already exists in the account."
}
