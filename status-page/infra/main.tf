terraform {
  required_version = ">= 1.6"
  required_providers {
    aws     = { source = "hashicorp/aws", version = "~> 5.0" }
    archive = { source = "hashicorp/archive", version = "~> 2.4" }
  }

  # State lives in the existing Atlas OpenTofu state bucket (versioned), under its own key.
  # S3-native locking: that bucket has no DynamoDB lock table.
  backend "s3" {
    bucket       = "crcmis-tofu-state"
    key          = "status-page/terraform.tfstate"
    region       = "ap-southeast-1"
    use_lockfile = true
    encrypt      = true
  }
}

# Prober + aggregator + table live in Tokyo (independent of the ap-southeast-1 web stack).
provider "aws" {
  region = var.region
}

# CloudFront certificates must be in us-east-1.
provider "aws" {
  alias  = "use1"
  region = "us-east-1"
}

locals {
  name = "atlas-status"
  # Keep in sync with status-page/prober/src/config.js (id, name, group only).
  components = [
    { id = "web", name = "Atlas Web (MIS)", group = "Core" },
    { id = "signin", name = "Sign-in", group = "Core" },
    { id = "realtime", name = "Chat & live notifications", group = "Services" },
    { id = "mobile-api", name = "AtlasGo mobile API", group = "Services" },
    { id = "storage", name = "File storage", group = "Services" },
  ]
}

# ── Storage for the published JSON + static site ─────────────────────────────
resource "aws_s3_bucket" "site" {
  bucket = "${local.name}-site-${data.aws_caller_identity.me.account_id}"
}

data "aws_caller_identity" "me" {}

resource "aws_s3_bucket_public_access_block" "site" {
  bucket                  = aws_s3_bucket.site.id
  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

# ── Time-series table ────────────────────────────────────────────────────────
resource "aws_dynamodb_table" "checks" {
  name         = local.name
  billing_mode = "PAY_PER_REQUEST"
  hash_key     = "pk"
  range_key    = "sk"

  attribute {
    name = "pk"
    type = "S"
  }
  attribute {
    name = "sk"
    type = "S"
  }

  ttl {
    attribute_name = "ttl"
    enabled        = true
  }

  point_in_time_recovery {
    enabled = true
  }
}

# ── Probe secret (value is set by hand; Tofu never overwrites it) ────────────
resource "aws_ssm_parameter" "probe_secret" {
  name  = var.probe_secret_param
  type  = "SecureString"
  value = "CHANGE_ME"

  lifecycle {
    ignore_changes = [value]
  }
}

# ── Lambdas ──────────────────────────────────────────────────────────────────
data "archive_file" "prober" {
  type        = "zip"
  source_dir  = "${path.module}/../prober"
  excludes    = ["test", "node_modules"]
  output_path = "${path.module}/.build/prober.zip"
}

data "archive_file" "aggregator" {
  type        = "zip"
  source_dir  = "${path.module}/../aggregator"
  excludes    = ["test", "node_modules"]
  output_path = "${path.module}/.build/aggregator.zip"
}

data "aws_iam_policy_document" "assume_lambda" {
  statement {
    actions = ["sts:AssumeRole"]
    principals {
      type        = "Service"
      identifiers = ["lambda.amazonaws.com"]
    }
  }
}

resource "aws_iam_role" "prober" {
  name               = "${local.name}-prober"
  assume_role_policy = data.aws_iam_policy_document.assume_lambda.json
}

resource "aws_iam_role" "aggregator" {
  name               = "${local.name}-aggregator"
  assume_role_policy = data.aws_iam_policy_document.assume_lambda.json
}

resource "aws_iam_role_policy_attachment" "prober_logs" {
  role       = aws_iam_role.prober.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AWSLambdaBasicExecutionRole"
}

resource "aws_iam_role_policy_attachment" "aggregator_logs" {
  role       = aws_iam_role.aggregator.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AWSLambdaBasicExecutionRole"
}

resource "aws_iam_role_policy" "prober" {
  name = "access"
  role = aws_iam_role.prober.id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      { Effect = "Allow", Action = ["dynamodb:GetItem", "dynamodb:PutItem"], Resource = aws_dynamodb_table.checks.arn },
      { Effect = "Allow", Action = ["ssm:GetParameter"], Resource = aws_ssm_parameter.probe_secret.arn },
    ]
  })
}

resource "aws_iam_role_policy" "aggregator" {
  name = "access"
  role = aws_iam_role.aggregator.id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      { Effect = "Allow", Action = ["dynamodb:Query", "dynamodb:BatchGetItem", "dynamodb:PutItem"], Resource = aws_dynamodb_table.checks.arn },
      { Effect = "Allow", Action = ["s3:GetObject", "s3:PutObject"], Resource = "${aws_s3_bucket.site.arn}/*" },
      # Without ListBucket, S3 answers a missing key (e.g. incidents.json before the first post) with AccessDenied.
      { Effect = "Allow", Action = ["s3:ListBucket"], Resource = aws_s3_bucket.site.arn },
    ]
  })
}

resource "aws_lambda_function" "prober" {
  function_name    = "${local.name}-prober"
  role             = aws_iam_role.prober.arn
  runtime          = "nodejs22.x"
  handler          = "src/handler.handler"
  timeout          = 50
  filename         = data.archive_file.prober.output_path
  source_code_hash = data.archive_file.prober.output_base64sha256

  environment {
    variables = {
      STATUS_TABLE       = aws_dynamodb_table.checks.name
      PROBE_SECRET_PARAM = aws_ssm_parameter.probe_secret.name
      STATUS_BASE_URL    = var.monitored_base_url
    }
  }
}

resource "aws_lambda_function" "aggregator" {
  function_name    = "${local.name}-aggregator"
  role             = aws_iam_role.aggregator.arn
  runtime          = "nodejs22.x"
  handler          = "src/handler.handler"
  timeout          = 50
  filename         = data.archive_file.aggregator.output_path
  source_code_hash = data.archive_file.aggregator.output_base64sha256

  environment {
    variables = {
      STATUS_TABLE      = aws_dynamodb_table.checks.name
      STATUS_BUCKET     = aws_s3_bucket.site.bucket
      STATUS_COMPONENTS = jsonencode(local.components)
      STATUS_PUBLIC_URL = "https://${var.domain_name}"
    }
  }
}

# ── Schedules (every minute) ─────────────────────────────────────────────────
resource "aws_cloudwatch_event_rule" "minute" {
  name                = "${local.name}-minute"
  schedule_expression = "rate(1 minute)"
  # Off until the MIS routes (/api/ping, /api/_probe) are deployed and the WAF rule exists; otherwise the
  # prober would record false outages in the 90-day history.
  state = var.monitoring_enabled ? "ENABLED" : "DISABLED"
}

resource "aws_cloudwatch_event_target" "prober" {
  rule = aws_cloudwatch_event_rule.minute.name
  arn  = aws_lambda_function.prober.arn
}

resource "aws_cloudwatch_event_target" "aggregator" {
  rule = aws_cloudwatch_event_rule.minute.name
  arn  = aws_lambda_function.aggregator.arn
}

resource "aws_lambda_permission" "prober" {
  statement_id  = "AllowEventBridge"
  action        = "lambda:InvokeFunction"
  function_name = aws_lambda_function.prober.function_name
  principal     = "events.amazonaws.com"
  source_arn    = aws_cloudwatch_event_rule.minute.arn
}

resource "aws_lambda_permission" "aggregator" {
  statement_id  = "AllowEventBridge"
  action        = "lambda:InvokeFunction"
  function_name = aws_lambda_function.aggregator.function_name
  principal     = "events.amazonaws.com"
  source_arn    = aws_cloudwatch_event_rule.minute.arn
}

# Alerts: an alarm that notifies nobody is decoration. Set alert_email to receive them (confirm the subscription mail).
resource "aws_sns_topic" "alerts" {
  count = var.alert_email == "" ? 0 : 1
  name  = "${local.name}-alerts"
}

resource "aws_sns_topic_subscription" "alerts_email" {
  count     = var.alert_email == "" ? 0 : 1
  topic_arn = aws_sns_topic.alerts[0].arn
  protocol  = "email"
  endpoint  = var.alert_email
}

locals {
  alarm_actions = var.alert_email == "" ? [] : [aws_sns_topic.alerts[0].arn]
}

resource "aws_cloudwatch_metric_alarm" "prober_errors" {
  alarm_name          = "${local.name}-prober-errors"
  namespace           = "AWS/Lambda"
  metric_name         = "Errors"
  dimensions          = { FunctionName = aws_lambda_function.prober.function_name }
  statistic           = "Sum"
  period              = 300
  evaluation_periods  = 2
  threshold           = 3
  comparison_operator = "GreaterThanOrEqualToThreshold"
  treat_missing_data  = "notBreaching"
  alarm_actions       = local.alarm_actions
}

resource "aws_cloudwatch_metric_alarm" "aggregator_errors" {
  alarm_name          = "${local.name}-aggregator-errors"
  namespace           = "AWS/Lambda"
  metric_name         = "Errors"
  dimensions          = { FunctionName = aws_lambda_function.aggregator.function_name }
  statistic           = "Sum"
  period              = 300
  evaluation_periods  = 2
  threshold           = 3
  comparison_operator = "GreaterThanOrEqualToThreshold"
  treat_missing_data  = "notBreaching"
  alarm_actions       = local.alarm_actions
}

# ── Certificate (two-step: DNS validation is added by hand in Cloudflare) ────
resource "aws_acm_certificate" "site" {
  provider          = aws.use1
  domain_name       = var.domain_name
  validation_method = "DNS"

  lifecycle {
    create_before_destroy = true
  }
}

# Step 2 (set enable_cdn = true after the validation CNAME exists in Cloudflare).
resource "aws_acm_certificate_validation" "site" {
  count           = var.enable_cdn ? 1 : 0
  provider        = aws.use1
  certificate_arn = aws_acm_certificate.site.arn
}

# ── CloudFront (private bucket via OAC) ──────────────────────────────────────
resource "aws_cloudfront_origin_access_control" "site" {
  count                             = var.enable_cdn ? 1 : 0
  name                              = local.name
  origin_access_control_origin_type = "s3"
  signing_behavior                  = "always"
  signing_protocol                  = "sigv4"
}

resource "aws_cloudfront_response_headers_policy" "security" {
  count = var.enable_cdn ? 1 : 0
  name  = "${local.name}-security"

  security_headers_config {
    strict_transport_security {
      access_control_max_age_sec = 31536000
      include_subdomains         = true
      override                   = true
    }
    content_type_options {
      override = true
    }
    frame_options {
      frame_option = "DENY"
      override     = true
    }
    referrer_policy {
      referrer_policy = "strict-origin-when-cross-origin"
      override        = true
    }
  }
}

resource "aws_cloudfront_distribution" "site" {
  count               = var.enable_cdn ? 1 : 0
  enabled             = true
  aliases             = [var.domain_name]
  default_root_object = "index.html"
  price_class         = "PriceClass_All" # Philippines is served from Asia edges; PriceClass_100 would not include them.
  comment             = "Atlas status page"

  origin {
    domain_name              = aws_s3_bucket.site.bucket_regional_domain_name
    origin_id                = "site"
    origin_access_control_id = aws_cloudfront_origin_access_control.site[0].id
  }

  default_cache_behavior {
    target_origin_id           = "site"
    viewer_protocol_policy     = "redirect-to-https"
    allowed_methods            = ["GET", "HEAD"]
    cached_methods             = ["GET", "HEAD"]
    compress                   = true
    # Managed-CachingOptimized: honors the origin's Cache-Control (min TTL 1s, max 1 year) and, unlike
    # UseOriginCacheControlHeaders, does NOT forward the viewer's Host header (S3 answers NotFound to a foreign Host).
    cache_policy_id            = "658327ea-f89d-4fab-a63d-7e88639e58f6"
    response_headers_policy_id = aws_cloudfront_response_headers_policy.security[0].id
  }

  # A private bucket answers a missing file with 403 AccessDenied XML (no ListBucket). Show a friendly page instead,
  # but keep the 404 STATUS so a missing JSON file stays "missing" for the page and for scripts (no SPA fallback to 200).
  # Short error caching so a file published a moment later (e.g. feed.xml) is served almost immediately.
  custom_error_response {
    error_code            = 403
    response_code         = 404
    response_page_path    = "/404.html"
    error_caching_min_ttl = 10
  }

  custom_error_response {
    error_code            = 404
    response_code         = 404
    response_page_path    = "/404.html"
    error_caching_min_ttl = 10
  }

  restrictions {
    geo_restriction {
      restriction_type = "none"
    }
  }

  viewer_certificate {
    acm_certificate_arn      = aws_acm_certificate_validation.site[0].certificate_arn
    ssl_support_method       = "sni-only"
    minimum_protocol_version = "TLSv1.2_2021"
  }
}

data "aws_iam_policy_document" "bucket" {
  count = var.enable_cdn ? 1 : 0
  statement {
    actions   = ["s3:GetObject"]
    resources = ["${aws_s3_bucket.site.arn}/*"]
    principals {
      type        = "Service"
      identifiers = ["cloudfront.amazonaws.com"]
    }
    condition {
      test     = "StringEquals"
      variable = "AWS:SourceArn"
      values   = [aws_cloudfront_distribution.site[0].arn]
    }
  }
}

resource "aws_s3_bucket_policy" "site" {
  count  = var.enable_cdn ? 1 : 0
  bucket = aws_s3_bucket.site.id
  policy = data.aws_iam_policy_document.bucket[0].json
}

# ── Let the production MIS publish incidents.json ────────────────────────────
# The MIS task role (managed in the Atlas IaC) gets ONE extra inline policy from this module: write the single
# incidents.json key in the status bucket, and invalidate this one distribution. It cannot touch status.json,
# override.json, feed.xml or the site files.
data "aws_iam_role" "mis_task" {
  name = var.mis_task_role_name
}

resource "aws_iam_role_policy" "mis_status_publish" {
  name = "StatusPageAccess"
  role = data.aws_iam_role.mis_task.name
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = concat(
      [{ Effect = "Allow", Action = ["s3:PutObject"], Resource = "${aws_s3_bucket.site.arn}/incidents.json" }],
      var.enable_cdn ? [{ Effect = "Allow", Action = ["cloudfront:CreateInvalidation"], Resource = aws_cloudfront_distribution.site[0].arn }] : [],
    )
  })
}

# ── Site deploy from CI via OIDC (no long-lived keys) ────────────────────────
resource "aws_iam_openid_connect_provider" "ci" {
  count           = var.create_oidc_provider ? 1 : 0
  url             = "https://token.actions.githubusercontent.com"
  client_id_list  = ["sts.amazonaws.com"]
  thumbprint_list = ["6938fd4d98bab03faadb97b34396831e3780aea1"]
}

data "aws_iam_openid_connect_provider" "ci" {
  count = var.create_oidc_provider ? 0 : 1
  url   = "https://token.actions.githubusercontent.com"
}

locals {
  oidc_arn = var.create_oidc_provider ? aws_iam_openid_connect_provider.ci[0].arn : data.aws_iam_openid_connect_provider.ci[0].arn
}

# Only workflow runs on the main branch of the configured repository can assume the role.
data "aws_iam_policy_document" "site_deploy_assume" {
  statement {
    actions = ["sts:AssumeRoleWithWebIdentity"]
    principals {
      type        = "Federated"
      identifiers = [local.oidc_arn]
    }
    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:aud"
      values   = ["sts.amazonaws.com"]
    }
    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:sub"
      values   = ["repo:${var.deploy_repo}:ref:refs/heads/main"]
    }
  }
}

resource "aws_iam_role" "site_deploy" {
  name               = "${local.name}-site-deploy"
  assume_role_policy = data.aws_iam_policy_document.site_deploy_assume.json
}

# The role can replace the site files only. It cannot touch status.json, incidents.json, override.json or feed.xml.
resource "aws_iam_role_policy" "site_deploy" {
  name = "deploy"
  role = aws_iam_role.site_deploy.id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = concat(
      [
        { Effect = "Allow", Action = ["s3:ListBucket"], Resource = aws_s3_bucket.site.arn },
        {
          Effect = "Allow"
          Action = ["s3:PutObject", "s3:DeleteObject"]
          Resource = [
            "${aws_s3_bucket.site.arn}/assets/*",
            "${aws_s3_bucket.site.arn}/index.html",
            "${aws_s3_bucket.site.arn}/atlas-logo.png",
            "${aws_s3_bucket.site.arn}/atlas-logo-white.png",
            "${aws_s3_bucket.site.arn}/favicon.png",
            "${aws_s3_bucket.site.arn}/404.html",
            "${aws_s3_bucket.site.arn}/feed.xsl",
          ]
        },
      ],
      var.enable_cdn ? [{ Effect = "Allow", Action = ["cloudfront:CreateInvalidation"], Resource = aws_cloudfront_distribution.site[0].arn }] : [],
    )
  })
}
