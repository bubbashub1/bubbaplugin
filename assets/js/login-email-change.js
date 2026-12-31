document.addEventListener("DOMContentLoaded", async () => {
    const form=document.getElementById("emailChangeForm"), message=document.getElementById("message"), current=document.getElementById("current");
    if(!form||!message||!current)return;
    let csrf="";
    try {
        const r=await fetch("/api/auth.php?action=me",{credentials:"same-origin",cache:"no-store",referrerPolicy:"no-referrer"});
        const d=await r.json();
        if(!r.ok||!d.ok||!d.user?.id||(!d.family_authenticated&&!d.leader_authenticated))throw Error("Please sign in to change your login email.");
        if(!["family","leader"].includes(d.user.role))throw Error("Contact support to update your account email.");
        csrf=d.csrf||"";
        if(!csrf)throw Error("Please sign in again.");
        current.textContent="Current login email: "+d.user.email;
        message.textContent="";form.hidden=false;
    } catch(e) {message.textContent=e.message||"Unable to check your account.";return;}
    form.addEventListener("submit",async e=>{
        e.preventDefault();const button=form.querySelector("button");
        button.disabled=true;message.textContent="Sending confirmation emails…";
        try {
            const body=Object.fromEntries(new FormData(form));body.csrf=csrf;
            const r=await fetch("/api/login-email-change.php?action=request",{method:"POST",credentials:"same-origin",cache:"no-store",referrerPolicy:"no-referrer",headers:{"Content-Type":"application/json"},body:JSON.stringify(body)});
            const d=await r.json();message.textContent=d.message||"Unable to request this change.";
            if(r.ok&&d.ok)form.hidden=true;
        }catch(e){message.textContent="Unable to request this change. Please try again.";}
        finally{form.elements.current_password.value="";button.disabled=false;}
    });
});