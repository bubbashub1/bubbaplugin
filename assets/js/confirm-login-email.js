(() => {
    const token=new URLSearchParams(location.hash.slice(1)).get("token")||"";
    try { history.replaceState(null,"",location.pathname); } catch(e){}
    document.addEventListener("DOMContentLoaded",()=>{
        const button=document.getElementById("confirmEmailChange"), message=document.getElementById("message");
        if(!button||!message)return;
        if(!/^[a-f0-9]{32}\.(old|new)\.[a-f0-9]{64}$/.test(token)){message.textContent="This confirmation link is invalid. Request a fresh link from your account.";return;}
        button.disabled=false;
        button.addEventListener("click",async()=>{
            button.disabled=true;message.textContent="Confirming…";
            try{
                const r=await fetch("/api/login-email-change.php?action=confirm",{method:"POST",credentials:"same-origin",cache:"no-store",referrerPolicy:"no-referrer",headers:{"Content-Type":"application/json"},body:JSON.stringify({token})});
                const d=await r.json();
                message.textContent=d.message||"Unable to confirm this link.";
                if(!d.ok&&r.status>=500)button.disabled=false;
            }catch(e){message.textContent="Unable to confirm this link. Please try again.";button.disabled=false;}
        });
    });
})();