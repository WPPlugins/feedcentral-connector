(function(){
	function summarize(names){
		if(names.length===0){return (window.nccTopicMapping&&window.nccTopicMapping.placeholder)||"";}
		if(names.length===1){return names[0];}
		return names[0]+" +"+(names.length-1);
	}
	function closeAll(except){
		document.querySelectorAll(".ncc-ms.ncc-js").forEach(function(ms){
			if(ms!==except){
				ms.querySelector(".ncc-ms-panel").hidden=true;
				ms.querySelector(".ncc-ms-button").setAttribute("aria-expanded","false");
			}
		});
	}
	function init(wrap){
		wrap.classList.add("ncc-js");
		var button=wrap.querySelector(".ncc-ms-button");
		var panel=wrap.querySelector(".ncc-ms-panel");
		var search=wrap.querySelector(".ncc-ms-search");
		var native=wrap.querySelector(".ncc-ms-native");
		var options=Array.prototype.slice.call(wrap.querySelectorAll(".ncc-ms-option"));
		var summaryEl=wrap.querySelector(".ncc-ms-summary");

		function selectedNames(){
			return options.filter(function(o){return o.getAttribute("aria-selected")==="true";})
				.map(function(o){return o.querySelector(".ncc-ms-option-label").textContent;});
		}
		function refreshSummary(){ summaryEl.textContent=summarize(selectedNames()); }
		function nativeOptionFor(value){
			for(var i=0;i<native.options.length;i++){ if(native.options[i].value===value){return native.options[i];} }
			return null;
		}
		function toggle(option){
			var nowSelected=option.getAttribute("aria-selected")!=="true";
			option.setAttribute("aria-selected", nowSelected?"true":"false");
			option.classList.toggle("is-selected", nowSelected);
			var nativeOption=nativeOptionFor(option.getAttribute("data-value"));
			if(nativeOption){ nativeOption.selected=nowSelected; }
			refreshSummary();
		}
		function setActive(option){
			options.forEach(function(o){o.classList.remove("is-active"); o.tabIndex=-1;});
			if(option){ option.classList.add("is-active"); option.tabIndex=0; option.focus(); }
		}
		function visibleOptions(){ return options.filter(function(o){return !o.classList.contains("is-hidden");}); }
		function open(){
			if(button.disabled){return;}
			closeAll(wrap);
			panel.hidden=false;
			button.setAttribute("aria-expanded","true");
			if(search){ search.value=""; options.forEach(function(o){o.classList.remove("is-hidden");}); search.focus(); }
			else { setActive(visibleOptions()[0]||null); }
		}
		function close(){
			panel.hidden=true;
			button.setAttribute("aria-expanded","false");
		}

		button.addEventListener("click", function(){ panel.hidden ? open() : close(); });
		button.addEventListener("keydown", function(e){
			if(e.key==="ArrowDown"||e.key==="Enter"||e.key===" "){ e.preventDefault(); open(); }
		});
		document.addEventListener("click", function(e){ if(!wrap.contains(e.target)){ close(); } });
		wrap.addEventListener("keydown", function(e){
			if(e.key==="Escape"){ close(); button.focus(); }
		});

		options.forEach(function(option){
			option.addEventListener("click", function(){ toggle(option); });
			option.addEventListener("keydown", function(e){
				if(e.key==="Enter"||e.key===" "){ e.preventDefault(); toggle(option); }
				else if(e.key==="ArrowDown"){ e.preventDefault(); var vis=visibleOptions(); setActive(vis[Math.min(vis.indexOf(option)+1,vis.length-1)]); }
				else if(e.key==="ArrowUp"){ e.preventDefault(); var vis2=visibleOptions(); setActive(vis2[Math.max(vis2.indexOf(option)-1,0)]); }
				else if(e.key==="Escape"){ close(); button.focus(); }
			});
		});

		if(search){
			search.addEventListener("keydown", function(e){
				if(e.key==="ArrowDown"){ e.preventDefault(); setActive(visibleOptions()[0]||null); }
				else if(e.key==="Escape"){ close(); button.focus(); }
			});
			search.addEventListener("input", function(){
				var term=search.value.toLowerCase();
				options.forEach(function(o){
					var matches=o.querySelector(".ncc-ms-option-label").textContent.toLowerCase().indexOf(term)!==-1;
					o.classList.toggle("is-hidden", !matches);
				});
			});
		}

		// Live-enable a mapping control the instant its Topic is subscribed in this same
		// page view (and vice versa) — never requires a page reload to map-then-subscribe
		// in one Save. The underlying <select> is never disabled either way (§ above).
		var row=wrap.closest("tr");
		var checkbox=row?row.querySelector("input[name=\"category_keys[]\"]"):null;
		if(checkbox){
			checkbox.addEventListener("change", function(){
				wrap.classList.toggle("ncc-ms-dim", !checkbox.checked);
				button.disabled=false; // never actually blocks interaction — dimming is cosmetic only.
			});
		}
	}

	document.addEventListener("DOMContentLoaded", function(){
		document.querySelectorAll(".ncc-ms").forEach(init);
	});
})();
