document.addEventListener("DOMContentLoaded",async()=>{const form=document.getElementById("authForm"),msg=document.getElementById("authMessage"),title=document.getElementById("authTitle"),intro=document.getElementById("authIntro"),submit=document.getElementById("authSubmit"),confirm=document.getElementById("confirmWrap"),terms=document.getElementById("termsWrap"),google=document.getElementById("googleSignIn");if(!form)return;const qs=new URLSearchParams(location.search),accountType=document.getElementById("authAccountType"),next=(()=>{const candidate=qs.get("next");if(!candidate)return "";try{const decoded=decodeURIComponent(candidate);const u=new URL(decoded,location.origin);return u.origin===location.origin&&/^https?:$/.test(u.protocol)&&!/%2f|%5c/i.test(u.pathname)?u.pathname+u.search+u.hash:""}catch{return ""}})(),eventMode=qs.get("event")==="1",tabs=document.querySelectorAll("[data-auth-mode]");let mode=qs.get("mode")==="register"?"register":"login",csrf="";const message=(t,e=false)=>{msg.textContent=t;msg.classList.toggle("is-error",e)};const sessionDebugText=(...values)=>values.filter(v=>v&&v.session_debug).map(v=>JSON.stringify(v.session_debug)).join(" → ");const readJson=async r=>{const raw=await r.text();if(!raw.trim())throw Error("The account service returned an empty response (HTTP "+r.status+"). Please try again or check the server error log.");let data;try{data=JSON.parse(raw)}catch{throw Error("The account service returned an invalid response (HTTP "+r.status+"). Please check the PHP error log.")}return data};const setMode=m=>{if(accountType?.value==="volunteer"&&m==="register")m="login";mode=m;const forgot=document.getElementById("forgotWrap"),names=document.getElementById("nameWrap"),eventCode=document.getElementById("eventCodeWrap");if(forgot)forgot.hidden=m!=="login";const reg=m==="register";if(accountType){accountType.disabled=false;}const volunteer=accountType?.value==="volunteer";const volunteerNote=document.getElementById("volunteerLoginNote");if(volunteerNote)volunteerNote.hidden=!volunteer;tabs.forEach(t=>{if(t.dataset.authMode==="register")t.hidden=volunteer;});if(names)names.hidden=!reg||(accountType&&accountType.value==="leader");if(eventCode)eventCode.hidden=!reg||(accountType&&accountType.value==="leader");const organisationWrap=document.getElementById("organisationNameWrap"),organisationInput=document.getElementById("organisationName");const leaderRegistration=reg&&accountType?.value==="leader";if(organisationWrap)organisationWrap.hidden=!leaderRegistration;if(organisationInput)organisationInput.required=!!leaderRegistration;title.textContent=reg?"Create your Bubba Hub account":"Sign in to your Bubba Hub account";intro.textContent=reg?"Choose Family or Class leader, then create your account with your email and password.":"Access your family hub or class leader portal from one sign-in page.";submit.textContent=reg?"Create account":"Sign in";confirm.hidden=!reg;confirm.querySelector("input").required=reg;terms.hidden=!reg;terms.querySelector("input").required=reg;tabs.forEach(t=>{const a=t.dataset.authMode===m;t.classList.toggle("active",a);t.setAttribute("aria-selected",String(a))});message("")};document.querySelectorAll("[data-password-toggle]").forEach(toggle=>{const target=document.getElementById(toggle.dataset.passwordToggle);if(!target)return;toggle.addEventListener("click",()=>{const reveal=target.type==="password";target.type=reveal?"text":"password";toggle.textContent=reveal?"Hide password":"Show password";toggle.setAttribute("aria-pressed",String(reveal));});});tabs.forEach(t=>t.onclick=()=>setMode(t.dataset.authMode));if(accountType){accountType.value=["leader","volunteer"].includes(qs.get("context"))?qs.get("context"):next.startsWith("/leader/")||next.startsWith("/claim-invitation.html")?"leader":next.startsWith("/team-hub/")?"volunteer":"family";accountType.addEventListener("change",()=>setMode(mode));}try{const r=await fetch("/api/auth.php?action=me&debug_session=1",{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}}),d=await readJson(r);csrf=d.csrf||"";if(d.authenticated){const wantsVolunteer=accountType?.value==="volunteer"||next.startsWith("/team-hub/");if(wantsVolunteer){if(d.user?.role==="volunteer"){location.replace("/team-hub/");return}message("This account does not have approved team access.",true)}const wantsLeader=accountType?.value==="leader"||next.startsWith("/leader/");if(wantsVolunteer){}else if(wantsLeader){if(d.leader_authenticated&&d.user?.role==="leader"){location.replace((next.startsWith("/leader/")||next.startsWith("/claim-invitation.html"))?next:"/leader/");return}message("Your leader session is not active. Please sign in as a class leader.",true)}else if(d.family_authenticated||d.is_admin){location.replace(next&&!next.startsWith("/leader/")?next:"/account.html");return}}}catch(e){}setMode(eventMode?"register":mode);if(eventMode){const ec=form.elements.event_code;if(ec)ec.value="BUBBAEVENT26";}

const turnstileWrap=document.getElementById("turnstileWrap"),turnstileMessage=document.getElementById("turnstileMessage");
let turnstileEnabled=false,turnstileConfigLoaded=false,turnstileToken="",turnstileWidgetId=null,turnstileWidgetReady=false;
const updateTurnstileVisibility=()=>{if(turnstileWrap)turnstileWrap.hidden=mode!=="register"||!turnstileEnabled;};
try{
 const response=await fetch("/api/turnstile-config.php",{credentials:"same-origin",cache:"no-store"});
 const config=await readJson(response);
 if(!response.ok)throw Error("Security check configuration could not be loaded.");
 turnstileConfigLoaded=true;
 if(config.enabled&&config.site_key){
  turnstileEnabled=true;updateTurnstileVisibility();
  const script=document.createElement("script");
  script.src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
  script.async=true;
  script.onload=()=>{
   if(!window.turnstile){if(turnstileMessage)turnstileMessage.textContent="Security check unavailable. Please refresh and try again.";return;}
   try{
    turnstileWidgetId=window.turnstile.render("#turnstileWidget",{sitekey:config.site_key,callback:token=>{turnstileToken=token;turnstileWidgetReady=true;if(turnstileMessage)turnstileMessage.textContent="Security check complete.";},"expired-callback":()=>{turnstileToken="";turnstileWidgetReady=false;if(turnstileMessage)turnstileMessage.textContent="Security check expired. Please try again.";},"error-callback":()=>{turnstileToken="";turnstileWidgetReady=false;if(turnstileMessage)turnstileMessage.textContent="Security check unavailable. Please retry.";}});
   }catch(_){if(turnstileMessage)turnstileMessage.textContent="Security check unavailable. Please refresh and try again.";}
  };
  script.onerror=()=>{if(turnstileMessage)turnstileMessage.textContent="Security check could not load. Please refresh and try again.";};
  document.head.append(script);
 }
}catch(_){turnstileConfigLoaded=false;if(turnstileMessage)turnstileMessage.textContent="Security check configuration unavailable. Please refresh and try again.";}
tabs.forEach(t=>t.addEventListener("click",()=>{turnstileToken="";turnstileWidgetReady=false;if(window.turnstile&&turnstileWidgetId!==null)window.turnstile.reset(turnstileWidgetId);updateTurnstileVisibility();}));

const verifyWrap=document.getElementById("leaderVerifyWrap"),verifyButton=document.getElementById("resendLeaderVerification"),verifyMessage=document.getElementById("leaderVerifyMessage");
const syncVerify=()=>{if(verifyWrap)verifyWrap.hidden=true;if(verifyMessage)verifyMessage.textContent="";};
const showVerify=()=>{if(verifyWrap&&accountType?.value==="leader")verifyWrap.hidden=false;};
accountType?.addEventListener("change",syncVerify);
tabs.forEach(t=>t.addEventListener("click",syncVerify));
syncVerify();
if(verifyButton)verifyButton.addEventListener("click",async()=>{
 const email=String(form.elements.email?.value||"").trim();
 if(!email||!form.elements.email.checkValidity()){verifyMessage.textContent="Enter your leader account email address first.";return;}
 verifyButton.disabled=true;verifyMessage.textContent="Requesting verification email…";
 try{
  if(!csrf){const r=await fetch("/api/auth.php?action=me&debug_session=1",{credentials:"same-origin",cache:"no-store"});const d=await readJson(r);csrf=d.csrf||"";}
  const r=await fetch("/api/auth.php?action=resend_verification",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","Accept":"application/json"},body:JSON.stringify({email,csrf,context:"leader",return_to:next.startsWith("/claim-invitation.html?")?next:""})});
  const d=await readJson(r);
  verifyMessage.textContent=d.message||(r.ok?"If an unverified account exists, a link will be sent.":"Please try again later.");
 }catch(e){verifyMessage.textContent=e.message||"Could not request a verification email.";}
 finally{verifyButton.disabled=false;}
});

let googleRenderSequence=0;
const renderGoogle=async()=>{
  const wrap=document.getElementById("googleSignInWrap");
  if(!google||!wrap)return;
  const context=accountType?.value==="leader"?"leader":accountType?.value==="family"?"family":"volunteer";
  wrap.hidden=context==="volunteer";
  if(context==="volunteer")return;
  const sequence=++googleRenderSequence;
  google.innerHTML='<span class="auth-google-loading">Preparing Google sign-in…</span>';
  try{
    const nonceResponse=await fetch("/api/auth.php?action=google_nonce&debug_session=1",{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});
    const nonceData=await readJson(nonceResponse);
    if(!nonceResponse.ok||!nonceData.ok||!nonceData.nonce)throw Error(nonceData.message||"Google sign-in is not available right now.");
    csrf=nonceData.csrf||csrf;
    const started=Date.now();
    while(!window.BUBBAHUB_GOOGLE_CLIENT_ID||!window.google?.accounts?.id){
      if(Date.now()-started>12000)throw Error("Google sign-in could not be loaded. Please check your connection and try again.");
      await new Promise(resolve=>setTimeout(resolve,150));
    }
    if(sequence!==googleRenderSequence)return;
    google.innerHTML="";
    window.google.accounts.id.initialize({
      client_id:window.BUBBAHUB_GOOGLE_CLIENT_ID,
      nonce:nonceData.nonce,
      callback:async response=>{
        try{
          const payload={
            credential:response.credential,
            csrf,
            context,
            organisation_name:String(form.elements.organisation_name?.value||"").trim(),
            terms:!!document.getElementById("terms")?.checked
          };
          const r=await fetch("/api/auth.php?action=google&debug_session=1",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json",Accept:"application/json"},body:JSON.stringify(payload)});
          const d=await readJson(r);
          if(!r.ok||!d.ok){
            if((context==="leader"&&d.error==="leader_registration_details_required")||(context==="family"&&d.error==="social_registration_terms_required")){setMode("register");terms?.classList.add("auth-terms-attention");terms?.scrollIntoView({behavior:"smooth",block:"center"});document.getElementById("terms")?.focus({preventScroll:true});setTimeout(()=>terms?.classList.remove("auth-terms-attention"),5000);}
            throw Error((d.message||"Google sign-in could not be completed.")+(d.exception_debug?" Diagnostic: "+JSON.stringify(d.exception_debug):"")+(sessionDebugText(d)?" Session diagnostics: "+sessionDebugText(d):""));
          }
          if(d.csrf)csrf=d.csrf;
          // Confirm the regenerated PHP session is readable on a fresh request before redirecting.
          const check=await fetch("/api/auth.php?action=me&debug_session=1",{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});
          const session=await readJson(check);
          const signedInAs=d.user?.role==="leader"?"leader":"family";
          const sessionConfirmed=check.ok&&(signedInAs==="leader"?session.leader_authenticated&&session.user?.role==="leader":session.authenticated&&(session.family_authenticated||session.is_admin));
          if(!sessionConfirmed){
            const detail=!check.ok||session.ok===false
              ?(session.message||"The account service could not verify your session (HTTP "+check.status+").")
              :"The sign-in request succeeded, but this browser did not receive an authenticated Family session. Please allow site cookies and try again.";
            message("Google accepted your sign-in, but Bubba Hub could not finish checking your Family session. "+detail+(sessionDebugText(d,session)?" Session diagnostics: "+sessionDebugText(d,session):""),true);
            return;
          }
          location.replace(signedInAs==="leader"?(next.startsWith("/leader/")||next.startsWith("/claim-invitation.html")?next:"/leader/"):(next&&!next.startsWith("/leader/")?next:"/account.html"));
        }catch(e){await renderGoogle();message(e.message||"Please try again.",true);}
      }
    });
    window.google.accounts.id.renderButton(google,{type:"standard",theme:"outline",size:"large",text:"continue_with",shape:"rectangular",width:Math.min(400,Math.max(220,google.clientWidth||400))});
  }catch(e){
    if(sequence!==googleRenderSequence)return;
    google.innerHTML="";
    const retry=document.createElement("button");
    retry.type="button";
    retry.className="google-signin-button";
    retry.textContent="Continue with Google";
    retry.addEventListener("click",()=>renderGoogle());
    google.appendChild(retry);
    message(e.message||"Google sign-in could not be loaded. Please try again.",true);
  }
};
if(google){
  renderGoogle();
  accountType?.addEventListener("change",()=>renderGoogle());
}


form.addEventListener("submit",async e=>{e.preventDefault();message(mode==="login"?"Signing in…":"Creating your account…");submit.disabled=true;try{const p=Object.fromEntries(new FormData(form));delete p.terms;p.csrf=csrf;if(mode==="register"){if(!turnstileConfigLoaded)throw Error("The security check could not load. Please refresh and try again.");if(turnstileEnabled){if(!turnstileWidgetReady||!turnstileToken)throw Error("Please complete the security check before creating an account.");p.turnstile_token=turnstileToken;}}const leader=accountType&&accountType.value==="leader";if(mode==="register"&&leader){p.terms=!!document.getElementById("terms")?.checked;p.organisation_name=String(form.elements.organisation_name?.value||"").trim();p.return_to=next.startsWith("/claim-invitation.html?")?next:"";}const action=mode==="register"&&leader?"leader_register":mode;const r=await fetch("/api/auth.php?action="+action+"&debug_session=1",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json",Accept:"application/json"},body:JSON.stringify(p)}),d=await readJson(r);if(!r.ok||!d.ok){if(mode==="login"&&leader&&d.error==="email_not_verified")showVerify();throw Error(d.message||"We could not complete that request.");}csrf=d.csrf||csrf;if(mode==="register"&&turnstileEnabled){turnstileToken="";turnstileWidgetReady=false;if(window.turnstile&&turnstileWidgetId!==null)window.turnstile.reset(turnstileWidgetId);}if(mode==="register"&&leader){showVerify();message(d.verification_email_sent===false?"Your leader account was created, but we could not send the verification email. Please contact support.":"Your leader account was created. Check your email for the verification link.");submit.disabled=false;return;}if(mode==="login"&&p.context==="volunteer"){location.replace("/team-hub/");return}if(mode==="login"&&(p.context==="leader"||p.context==="family")){const check=await fetch("/api/auth.php?action=me&debug_session=1",{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});const session=await readJson(check);const confirmed=check.ok&&(p.context==="leader"?session.leader_authenticated&&session.user?.role==="leader":session.authenticated&&(session.family_authenticated||session.is_admin));if(!confirmed){const detail=!check.ok||session.ok===false?(session.message||"The account service could not verify your session (HTTP "+check.status+")."):"The sign-in request succeeded, but this browser did not receive an authenticated Family session. Please allow site cookies and try again.";message("Sign-in was accepted, but Bubba Hub could not finish checking your session. "+detail+(sessionDebugText(d,session)?" Session diagnostics: "+sessionDebugText(d,session):""),true);submit.disabled=false;return}location.replace(p.context==="leader"?((next.startsWith("/leader/")||next.startsWith("/claim-invitation.html"))?next:"/leader/"):(next&&!next.startsWith("/leader/")?next:"/account.html"));return}if(mode==="login"&&p.context==="volunteer"){location.replace("/team-hub/");return}}catch(e){if(mode==="register"&&turnstileEnabled){turnstileToken="";turnstileWidgetReady=false;if(window.turnstile&&turnstileWidgetId!==null)window.turnstile.reset(turnstileWidgetId);}message(e.message||"Please try again.",true);submit.disabled=false}})});