output "acm_validation_records" {
  description = "Add these in the Cloudflare DNS zone for bugsaymis.online as DNS-only (grey cloud) CNAMEs."
  value = [for o in aws_acm_certificate.site.domain_validation_options : {
    name  = o.resource_record_name
    type  = o.resource_record_type
    value = o.resource_record_value
  }]
}

output "cloudfront_domain" {
  description = "Target of the status CNAME (DNS-only) once enable_cdn = true."
  value       = var.enable_cdn ? aws_cloudfront_distribution.site[0].domain_name : null
}

output "bucket_name" {
  value = aws_s3_bucket.site.bucket
}

output "distribution_id" {
  value = var.enable_cdn ? aws_cloudfront_distribution.site[0].id : null
}

output "deploy_role_arn" {
  description = "Set as the repository variable STATUS_DEPLOY_ROLE_ARN."
  value       = aws_iam_role.site_deploy.arn
}
