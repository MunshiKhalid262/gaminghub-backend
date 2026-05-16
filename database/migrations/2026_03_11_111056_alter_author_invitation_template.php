<?php

use Illuminate\Database\Migrations\Migration;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;

return new class extends Migration
{
    public function up(): void
    {
        $appName = "Realorvirtual";

        $template = [
            'name' => EmailTemplateConst::AUTHOR_INVITATION,
            'subject' => $appName . ' - Verify Your Author Account',
            'body' => $this->buildTemplate(),
            'is_active' => true,
            'updated_by' => null,
            'updated_at' => now(),
        ];

        EmailTemplate::updateOrCreate(
            ['name' => EmailTemplateConst::AUTHOR_INVITATION],
            $template
        );
    }

    public function down(): void
    {
        EmailTemplate::where('name', EmailTemplateConst::AUTHOR_INVITATION)->delete();
    }

    private function buildTemplate(): string
    {
        return <<<'HTML'
<!doctype html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">

<title>Welcome to Realorvirtual – Author Account Activation</title>

<style>

@import url("https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600&family=Inter:wght@400;500&display=swap");

*{margin:0;padding:0;box-sizing:border-box;}

body{
background-color:#0d1020;
font-family:"Inter", Arial, sans-serif;
}

.email-wrapper{
width:100%;
background-color:#0d1020;
padding:40px 20px;
}

.email-container{
max-width:600px;
margin:0 auto;
background-color:#111628;
border-radius:16px;
overflow:hidden;
}

.header{
padding:48px 48px 32px;
text-align:center;
}

.logo-wrap{
display:inline-block;
margin-bottom:36px;
}

.email-title{
font-family:"Cinzel", Georgia, serif;
font-size:22px;
font-weight:400;
color:#e8eaf2;
text-align:left;
}

.email-body{
padding:8px 48px 40px;
}

.greeting{
font-size:15px;
color:#c5c8d8;
line-height:1.7;
margin-bottom:4px;
}

.brand-inline{
font-family:"Cinzel", Georgia, serif;
font-weight:600;
background:linear-gradient(135deg,#e879b0 0%,#a78bfa 50%,#60a5fa 100%);
-webkit-background-clip:text;
-webkit-text-fill-color:transparent;
}

.cta-wrap{
text-align:center;
padding:32px 0 36px;
}

.cta-button{
display:inline-block;
padding:16px 52px;
border-radius:50px;
font-size:15px;
font-weight:600;
color:#1a1030;
text-decoration:none;
background:linear-gradient(
90deg,
#d0d4fe 0%,
#cdf4f8 19%,
#d8feee 28%,
#f4fbd9 41%,
#ffedd7 53%,
#ffd1e4 64%,
#f0b8ef 80%,
#d1a7f3 88%,
#c29ff5 100%
);
}

.divider{
height:1px;
background:linear-gradient(90deg,transparent,rgba(167,139,250,0.25),transparent);
margin:0 48px 28px;
}

.info-block{
padding:0 48px;
margin-bottom:24px;
}

.info-block p{
font-size:14px;
color:#9aa0be;
line-height:1.75;
}

.info-link{
color:#a78bfa;
text-decoration:none;
word-break:break-all;
}

.email-footer{
padding:20px 48px 36px;
border-top:1px solid rgba(255,255,255,0.05);
}

.footer-text{
font-size:12px;
color:#5a607a;
line-height:1.6;
}

</style>

</head>

<body>

<div class="email-wrapper">

<table class="email-container" width="600" cellpadding="0" cellspacing="0">

<tr>
<td class="header">

<div class="logo-wrap">
<img
src="https://www.realorvirtual.com/images/welcome/RealorVirtual-WhiteColor.png"
alt="Realorvirtual"
width="160"
style="display:block;width:160px;height:auto;border:0;"
>
</div>

<h1 class="email-title">
Welcome to Realorvirtual – Author Account Activation
</h1>

</td>
</tr>

<tr>
<td class="email-body">

<p class="greeting">Hello {{name}},</p>

<p class="greeting">
You have been invited to join
<span class="brand-inline">Realorvirtual</span>
as an Author,
</p>

<p class="greeting">
Please verify your email address to activate your account.
</p>

<div class="cta-wrap">
<a href="{{verification_link}}" class="cta-button">
Verify Email
</a>
</div>

</td>
</tr>

<tr>
<td><div class="divider"></div></td>
</tr>

<tr>
<td class="info-block">
<p>
If the button doesn't work, copy and paste the link below into your browser :
<br>
<a href="{{verification_link}}" class="info-link">
{{verification_link}}
</a>
</p>
</td>
</tr>

<tr>
<td class="info-block">
<p>
After verifying your email, you will be redirected to create your password and access the Author Panel.
</p>
</td>
</tr>

<tr>
<td class="info-block">
<p>
If you did not expect this invitation, you may safely ignore this email.
</p>
</td>
</tr>

<tr>
<td class="email-footer">
<p class="footer-text">
This is an automated message from
<span class="brand-inline" style="font-size:12px">Realorvirtual</span>.
Please do not reply.
</p>
</td>
</tr>

</table>

</div>

</body>
</html>
HTML;
    }
};
