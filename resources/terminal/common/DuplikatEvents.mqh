#ifndef DUPLIKAT_EVENTS_MQH
#define DUPLIKAT_EVENTS_MQH

string bridge_events_stream="",bridge_events_scope="";
long bridge_events_ack=0,bridge_events_high=0,bridge_events_broker_cursor=0;
bool bridge_events_complete=true;
int bridge_events_lock=INVALID_HANDLE;
string bridge_event_refs[],bridge_event_tickets[],bridge_event_symbols[],bridge_event_sides[],bridge_event_sl[],bridge_event_tp[];
long bridge_event_volumes[];
bool bridge_event_present[];
string bridge_event_seen_keys[],bridge_event_seen_values[];
int bridge_event_seen_next=0;

string BridgeEventsHash(const string value)
{
   uchar bytes[],key[],digest[];
   int length=StringToCharArray(value,bytes,0,WHOLE_ARRAY,CP_UTF8);
   if(length<1 || ArrayResize(bytes,length-1)!=length-1 || CryptEncode(CRYPT_HASH_SHA256,bytes,key,digest)!=32) return "";
   string hex="";
   for(int index=0;index<32;index++) hex+=StringFormat("%02x",digest[index]);
   return hex;
}

string BridgeEventsPath(const long sequence)
{
   return bridge_journal_directory+"events-"+IntegerToString(sequence)+".evt";
}

bool BridgeEventsWrite(const string path,const string value)
{
   int handle=FileOpen(path+".next",FILE_WRITE|FILE_TXT|FILE_ANSI|FILE_COMMON);
   if(handle==INVALID_HANDLE) return false;
   bool saved=FileWriteString(handle,value+"\r\n")>0;
   FileFlush(handle); FileClose(handle);
   return saved && FileMove(path+".next",FILE_COMMON,path,FILE_COMMON|FILE_REWRITE);
}

bool BridgeEventsSaveState()
{
   string state="JE1|"+bridge_events_stream+"|"+IntegerToString(bridge_events_ack)+"|"+IntegerToString(bridge_events_high)+"|"+
      bridge_events_scope+"|"+(bridge_events_complete ? "1" : "0")+"|"+IntegerToString(bridge_events_broker_cursor);
   return BridgeEventsWrite(bridge_journal_directory+"events.state",state+"|"+BridgeEventsHash(state));
}

void BridgeEventsGap()
{
   bridge_events_complete=false;
   BridgeEventsSaveState();
   BridgeMarkDirty();
}

bool BridgeEventsRead(const long sequence,string &body)
{
   int handle=FileOpen(BridgeEventsPath(sequence),FILE_READ|FILE_TXT|FILE_ANSI|FILE_COMMON);
   if(handle==INVALID_HANDLE) return false;
   string header=FileReadString(handle);
   body=FileReadString(handle);
   bool ended=FileIsEnding(handle);
   FileClose(handle);
   return ended && StringLen(body)>0 && StringLen(body)<4096 && header==IntegerToString(sequence)+"|"+bridge_events_stream+"|"+BridgeEventsHash(body);
}

bool BridgeEventsInitialize(const string identity)
{
   bridge_events_scope=BridgeEventsHash(bridge_base_url+"|"+identity);
   bridge_events_lock=FileOpen(bridge_journal_directory+"events.lock",FILE_READ|FILE_WRITE|FILE_BIN|FILE_COMMON);
   if(bridge_events_lock==INVALID_HANDLE || bridge_events_scope=="") return false;
   string path=bridge_journal_directory+"events.state";
   int handle=FileOpen(path,FILE_READ|FILE_TXT|FILE_ANSI|FILE_COMMON);
   if(handle!=INVALID_HANDLE)
   {
      string state=FileReadString(handle); FileClose(handle);
      string fields[];
      if(StringSplit(state,'|',fields)!=8 || fields[0]!="JE1" || !BridgeUuid(fields[1]) || !BridgeDigits(fields[2]) ||
         !BridgeDigits(fields[3]) || fields[4]!=bridge_events_scope || (fields[5]!="0" && fields[5]!="1") || !BridgeDigits(fields[6])) return false;
      string prefix=fields[0]+"|"+fields[1]+"|"+fields[2]+"|"+fields[3]+"|"+fields[4]+"|"+fields[5]+"|"+fields[6];
      if(fields[7]!=BridgeEventsHash(prefix)) return false;
      bridge_events_stream=fields[1]; bridge_events_ack=StringToInteger(fields[2]); bridge_events_high=StringToInteger(fields[3]);
      bridge_events_complete=fields[5]=="1"; bridge_events_broker_cursor=StringToInteger(fields[6]);
      if(bridge_events_ack>bridge_events_high || bridge_events_high>9007199254740991 || bridge_events_high-bridge_events_ack>8192) return false;
   }
   else
   {
      if(FileIsExist(path,FILE_COMMON) || FileIsExist(bridge_journal_directory+"events.ready",FILE_COMMON)) return false;
      string seed=BridgeEventsHash(bridge_session+bridge_events_scope+IntegerToString((long)GetMicrosecondCount()));
      if(StringLen(seed)!=64) return false;
      bridge_events_stream=StringSubstr(seed,0,8)+"-"+StringSubstr(seed,8,4)+"-4"+StringSubstr(seed,13,3)+"-a"+StringSubstr(seed,17,3)+"-"+StringSubstr(seed,20,12);
      if(!BridgeEventsSaveState() || !BridgeEventsWrite(bridge_journal_directory+"events.ready","JE1")) return false;
   }
   for(int recovery=0;recovery<8192 && bridge_events_high-bridge_events_ack<8192;recovery++)
   {
      long next=bridge_events_high+1;
      if(!FileIsExist(BridgeEventsPath(next),FILE_COMMON))
      {
         if(!FileIsExist(BridgeEventsPath(next)+".next",FILE_COMMON)) break;
         if(!FileMove(BridgeEventsPath(next)+".next",FILE_COMMON,BridgeEventsPath(next),FILE_COMMON)) return false;
      }
      string body="";
      if(!BridgeEventsRead(next,body)) return false;
      bridge_events_high=next;
   }
   return BridgeEventsSaveState();
}

bool BridgeEventsRecord(const string kind,const string reference,const string ticket,const string symbol,const string side,const long volume,
   const string stopLoss,const string takeProfit,const string semanticKey="")
{
   bool ticketValid=StringLen(ticket)>0 && StringLen(ticket)<=20 && StringGetCharacter(ticket,0)!=48;
   for(int index=0;index<StringLen(ticket);index++) if(StringGetCharacter(ticket,index)<48 || StringGetCharacter(ticket,index)>57) ticketValid=false;
   if(bridge_events_stream=="" || !ticketValid || !BridgeSupportedSymbol(symbol) ||
      (side!="buy" && side!="sell") || (kind=="close" ? volume!=0 : volume<1) || volume>1000000000000 || StringLen(reference)<1 || StringLen(reference)>100 ||
      !BridgeDecimal(stopLoss) || !BridgeDecimal(takeProfit) || StringFind(stopLoss,"-")>=0 || StringFind(takeProfit,"-")>=0) { BridgeEventsGap(); return false; }
   string signature=kind+"|"+reference+"|"+ticket+"|"+symbol+"|"+side+"|"+IntegerToString(volume)+"|"+stopLoss+"|"+takeProfit;
   if(semanticKey!="")
      for(int index=0;index<ArraySize(bridge_event_seen_keys);index++)
         if(bridge_event_seen_keys[index]==semanticKey && bridge_event_seen_values[index]==signature) return true;
   if(bridge_events_high-bridge_events_ack>=8192 || bridge_events_high>=9007199254740991) { BridgeEventsGap(); return false; }
   long next=bridge_events_high+1,time=BridgeNowMillis();
   string canonical="EV1|"+bridge_events_stream+"|"+IntegerToString(next)+"|"+kind+"|"+reference+"|"+ticket+"|"+symbol+"|"+side+"|"+
      IntegerToString(volume)+"|"+IntegerToString(time)+"|"+stopLoss+"|"+takeProfit;
   string hash=BridgeEventsHash(canonical);
   if(StringLen(hash)!=64) { BridgeEventsGap(); return false; }
   string body="{\"sequence\":"+IntegerToString(next)+",\"event_id\":"+BridgeJsonString(hash)+",\"kind\":"+BridgeJsonString(kind)+
      ",\"position_ref\":"+BridgeJsonString(reference)+",\"ticket\":"+BridgeJsonString(ticket)+",\"symbol\":"+BridgeJsonString(symbol)+
      ",\"side\":"+BridgeJsonString(side)+",\"volume_micros\":"+IntegerToString(volume)+",\"occurred_at\":"+IntegerToString(time)+
      ",\"stop_loss\":"+BridgeJsonString(stopLoss)+",\"take_profit\":"+BridgeJsonString(takeProfit)+"}";
   string path=BridgeEventsPath(next);
   if(FileIsExist(path,FILE_COMMON) || FileIsExist(path+".next",FILE_COMMON) || !BridgeEventsWrite(path,IntegerToString(next)+"|"+bridge_events_stream+"|"+BridgeEventsHash(body)+"\r\n"+body)) { BridgeEventsGap(); return false; }
   bridge_events_high=next;
   if(!BridgeEventsSaveState()) { BridgeEventsGap(); return false; }
   if(semanticKey!="")
   {
      int at=ArraySize(bridge_event_seen_keys);
      if(at<4096) { ArrayResize(bridge_event_seen_keys,at+1); ArrayResize(bridge_event_seen_values,at+1); }
      else { at=bridge_event_seen_next; bridge_event_seen_next=(bridge_event_seen_next+1)%4096; }
      bridge_event_seen_keys[at]=semanticKey; bridge_event_seen_values[at]=signature;
   }
   BridgeMarkDirty();
   return true;
}

string BridgeEventsJson()
{
   string events="";
   for(long sequence=bridge_events_ack+1;sequence<=bridge_events_high && sequence<=bridge_events_ack+32;sequence++)
   {
      string body="";
      if(!BridgeEventsRead(sequence,body)) { BridgeEventsGap(); break; }
      if(events!="") events+=",";
      events+=body;
   }
   return "{\"stream_id\":"+BridgeJsonString(bridge_events_stream)+",\"capture_complete\":"+(bridge_events_complete ? "true" : "false")+",\"events\":["+events+"]}";
}

bool BridgeEventsAcknowledge(const string line)
{
   string fields[];
   if(StringSplit(line,'|',fields)!=3 || fields[0]!="DUPLIKATSEQUENCE" || fields[1]!=bridge_events_stream || !BridgeDigits(fields[2])) return false;
   long acknowledged=StringToInteger(fields[2]);
   if(acknowledged<bridge_events_ack || acknowledged>bridge_events_high) return false;
   long previous=bridge_events_ack;
   bridge_events_ack=acknowledged;
   if(!BridgeEventsSaveState()) { bridge_events_ack=previous; BridgeEventsGap(); return false; }
   for(long sequence=previous+1;sequence<=acknowledged;sequence++) FileDelete(BridgeEventsPath(sequence),FILE_COMMON);
   return true;
}

void BridgeEventsObserve(const string positions)
{
   for(int index=0;index<ArraySize(bridge_event_present);index++) bridge_event_present[index]=false;
   string lines[];
   int count=StringSplit(positions,'\n',lines);
   for(int line=0;line<count;line++)
   {
      if(lines[line]=="") continue;
      string f[];
      if(StringSplit(lines[line],'|',f)!=7 || !BridgeDigits(f[4])) { BridgeEventsGap(); return; }
      int at=-1;
      for(int index=0;index<ArraySize(bridge_event_refs);index++) if(bridge_event_refs[index]==f[0]) { at=index; break; }
      long volume=StringToInteger(f[4]);
      bool fresh=at<0;
      if(fresh)
      {
         at=ArraySize(bridge_event_refs);
         ArrayResize(bridge_event_refs,at+1); ArrayResize(bridge_event_tickets,at+1); ArrayResize(bridge_event_symbols,at+1);
         ArrayResize(bridge_event_sides,at+1); ArrayResize(bridge_event_volumes,at+1); ArrayResize(bridge_event_sl,at+1);
         ArrayResize(bridge_event_tp,at+1); ArrayResize(bridge_event_present,at+1);
      }
      if(fresh || bridge_event_tickets[at]!=f[1] || bridge_event_symbols[at]!=f[2] || bridge_event_sides[at]!=f[3] ||
         bridge_event_volumes[at]!=volume || bridge_event_sl[at]!=f[5] || bridge_event_tp[at]!=f[6])
         BridgeEventsRecord(fresh ? "open" : "amend",f[0],f[1],f[2],f[3],volume,f[5],f[6]);
      bridge_event_refs[at]=f[0]; bridge_event_tickets[at]=f[1]; bridge_event_symbols[at]=f[2]; bridge_event_sides[at]=f[3];
      bridge_event_volumes[at]=volume; bridge_event_sl[at]=f[5]; bridge_event_tp[at]=f[6]; bridge_event_present[at]=true;
   }
   for(int index=ArraySize(bridge_event_refs)-1;index>=0;index--)
   {
      if(bridge_event_present[index]) continue;
      BridgeEventsRecord("close",bridge_event_refs[index],bridge_event_tickets[index],bridge_event_symbols[index],bridge_event_sides[index],0,bridge_event_sl[index],bridge_event_tp[index]);
      int last=ArraySize(bridge_event_refs)-1;
      bridge_event_refs[index]=bridge_event_refs[last]; bridge_event_tickets[index]=bridge_event_tickets[last]; bridge_event_symbols[index]=bridge_event_symbols[last];
      bridge_event_sides[index]=bridge_event_sides[last]; bridge_event_volumes[index]=bridge_event_volumes[last]; bridge_event_sl[index]=bridge_event_sl[last];
      bridge_event_tp[index]=bridge_event_tp[last]; bridge_event_present[index]=bridge_event_present[last];
      ArrayResize(bridge_event_refs,last); ArrayResize(bridge_event_tickets,last); ArrayResize(bridge_event_symbols,last);
      ArrayResize(bridge_event_sides,last); ArrayResize(bridge_event_volumes,last); ArrayResize(bridge_event_sl,last); ArrayResize(bridge_event_tp,last); ArrayResize(bridge_event_present,last);
   }
}

void BridgeEventsClose()
{
   if(bridge_events_lock!=INVALID_HANDLE) FileClose(bridge_events_lock);
   bridge_events_lock=INVALID_HANDLE;
}

void BridgeEventsCheckpoint(const long brokerMillis)
{
   if(brokerMillis>bridge_events_broker_cursor)
   {
      bridge_events_broker_cursor=brokerMillis;
      if(!BridgeEventsSaveState()) BridgeEventsGap();
   }
}

#endif
