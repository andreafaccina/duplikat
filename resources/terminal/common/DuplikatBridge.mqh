#ifndef DUPLIKAT_BRIDGE_MQH
#define DUPLIKAT_BRIDGE_MQH

// Shared by the MT4/MT5 demo EAs. No terminal or broker password leaves the EA.
struct BridgeCommand
{
   string id;
   string kind;
   string symbol;
   string side;
   long volume_micros;
   string ticket;
   double stop_loss;
   double take_profit;
   int magic;
   long issued_at;
   long expires_at;
   bool netting;
   string position_ref;
   long before_volume_micros;
   long history_from_ms;
   string history_digest;
};

struct BridgeReceipt
{
   string command_id;
   string status;
   string ticket;
   long volume_micros;
   string error_code;
};

string bridge_base_url="";
string bridge_token="";
string bridge_session="";
string bridge_journal_directory="";
string bridge_pending_body="";
long bridge_sequence=1;
long bridge_pending_observed_at=0;
BridgeReceipt bridge_receipt;
bool bridge_has_receipt=false;
bool bridge_polling=false;
int bridge_last_http_status=0;
bool bridge_local_relay=false;
string bridge_relay_url="http://127.0.0.1:8091";
bool bridge_detect_each_poll=true;
bool bridge_snapshot_dirty=true;
string bridge_pending_fingerprint="";
string bridge_last_fingerprint="";
ulong bridge_last_upload_micros=0;
string bridge_configured_symbols[];

#include "DuplikatEvents.mqh"

long BridgeNowMillis()
{
   return (long)TimeGMT()*1000;
}

void BridgeMarkDirty()
{
   bridge_snapshot_dirty=true;
}

bool BridgeEnableLocalRelay(string relayUrl,const bool detectEachPoll)
{
   while(StringLen(relayUrl)>0 && StringSubstr(relayUrl,StringLen(relayUrl)-1)=="/") relayUrl=StringSubstr(relayUrl,0,StringLen(relayUrl)-1);
   if(StringFind(relayUrl,"http://")!=0 || !BridgeAllowedUrl(relayUrl,true))
   {
      Print("Duplikat: local relay requires an HTTP loopback origin.");
      return false;
   }
   bridge_local_relay=true;
   bridge_relay_url=relayUrl;
   bridge_detect_each_poll=detectEachPoll;
   bridge_snapshot_dirty=true;
   return true;
}

string BridgeJsonString(const string value)
{
   string result="\"";
   for(int index=0;index<StringLen(value);index++)
   {
      ushort character=StringGetCharacter(value,index);
      if(character==34) result+="\\\"";
      else if(character==92) result+="\\\\";
      else if(character<32) result+=StringFormat("\\u%04x",character);
      else result+=ShortToString(character);
   }
   return result+"\"";
}

bool BridgeDigits(const string value)
{
   if(StringLen(value)<1 || StringLen(value)>19 || (StringLen(value)>1 && StringGetCharacter(value,0)==48)) return false;
   for(int index=0;index<StringLen(value);index++)
   {
      ushort character=StringGetCharacter(value,index);
      if(character<48 || character>57) return false;
   }
   long parsed=StringToInteger(value);
   return parsed>=0 && IntegerToString(parsed)==value;
}

bool BridgeUuid(const string value)
{
   if(StringLen(value)!=36) return false;
   for(int index=0;index<36;index++)
   {
      ushort character=StringGetCharacter(value,index);
      if(index==8 || index==13 || index==18 || index==23)
      {
         if(character!=45) return false;
      }
      else if(!((character>=48 && character<=57) || (character>=97 && character<=102) || (character>=65 && character<=70))) return false;
   }
   return true;
}

bool BridgeDecimal(const string value)
{
   if(StringLen(value)<1 || StringLen(value)>25) return false;
   int dots=0;
   int digits=0;
   for(int index=0;index<StringLen(value);index++)
   {
      ushort character=StringGetCharacter(value,index);
      if(character==46) dots++;
      else if(character>=48 && character<=57) digits++;
      else return false;
   }
   return dots<=1 && digits>0 && StringToDouble(value)>=0 && StringToDouble(value)<1000000000;
}

bool BridgeSupportedSymbol(const string symbol)
{
   int length=StringLen(symbol);
   if(length<1 || length>40) return false;
   for(int index=0;index<length;index++)
   {
      ushort character=StringGetCharacter(symbol,index);
      if(!((character>=48 && character<=57) || (character>=65 && character<=90) || (character>=97 && character<=122) ||
           character==95 || character==46 || character==35 || character==45)) return false;
   }
   return true;
}

bool BridgeConfigureSymbols(const string configured)
{
   ArrayResize(bridge_configured_symbols,0);
   int length=StringLen(configured);
   if(length<1 || length>500 || StringGetCharacter(configured,0)==44 || StringGetCharacter(configured,length-1)==44 || StringFind(configured,",,")>=0) return false;
   string names[];
   int count=StringSplit(configured,',',names);
   if(count<1 || count>10) return false;
   for(int index=0;index<count;index++)
   {
      StringTrimLeft(names[index]);
      StringTrimRight(names[index]);
      if(!BridgeSupportedSymbol(names[index])) return false;
      for(int previous=0;previous<index;previous++) if(names[previous]==names[index]) return false;
   }
   for(int index=0;index<count;index++) if(!SymbolSelect(names[index],true)) return false;
   ArrayResize(bridge_configured_symbols,count);
   for(int index=0;index<count;index++) bridge_configured_symbols[index]=names[index];
   return true;
}

bool BridgeConfiguredSymbol(const string symbol)
{
   for(int index=0;index<ArraySize(bridge_configured_symbols);index++) if(bridge_configured_symbols[index]==symbol) return true;
   return false;
}

string BridgeAssetJson(const string asset)
{
   int length=StringLen(asset);
   if(length<1 || length>16) return "null";
   for(int index=0;index<length;index++)
   {
      ushort character=StringGetCharacter(asset,index);
      if(!((character>=65 && character<=90) || (index>0 && character>=48 && character<=57))) return "null";
   }
   return BridgeJsonString(asset);
}

string BridgeIsinJson(const string isin)
{
   if(StringLen(isin)!=12) return "null";
   for(int index=0;index<12;index++)
   {
      ushort character=StringGetCharacter(isin,index);
      if(index<2 && (character<65 || character>90)) return "null";
      if(index==11 && (character<48 || character>57)) return "null";
      if(!((character>=65 && character<=90) || (character>=48 && character<=57))) return "null";
   }
   return BridgeJsonString(isin);
}

string BridgeExpirationJson(const long expiration)
{
   return expiration>0 ? IntegerToString(expiration*1000) : "null";
}

string BridgeCurrencyJson(const string currency)
{
   if(StringLen(currency)!=3) return "null";
   for(int index=0;index<3;index++)
   {
      ushort character=StringGetCharacter(currency,index);
      if(character<65 || character>90) return "null";
   }
   return BridgeJsonString(currency);
}

string BridgeReceiptJson()
{
   if(!bridge_has_receipt) return "[]";
   string ticket=bridge_receipt.ticket=="" ? "null" : BridgeJsonString(bridge_receipt.ticket);
   string volume=bridge_receipt.volume_micros<0 ? "null" : IntegerToString(bridge_receipt.volume_micros);
   string error=bridge_receipt.error_code=="" ? "null" : BridgeJsonString(bridge_receipt.error_code);
   return "[{\"command_id\":"+BridgeJsonString(bridge_receipt.command_id)+",\"status\":"+BridgeJsonString(bridge_receipt.status)+
          ",\"ticket\":"+ticket+",\"volume_micros\":"+volume+",\"error_code\":"+error+"}]";
}

string BridgeJournalPath(const string commandId)
{
   return bridge_journal_directory+commandId+".csv";
}

bool BridgeReadReceiptHandle(const int handle,const string commandId,BridgeReceipt &receipt)
{
   if(!FileSeek(handle,0,SEEK_SET)) return false;
   receipt.command_id=FileReadString(handle);
   receipt.status=FileReadString(handle);
   receipt.ticket=FileReadString(handle);
   string volume=FileReadString(handle);
   receipt.error_code=FileReadString(handle);
   if(receipt.command_id!=commandId || (receipt.status!="filled" && receipt.status!="rejected" && receipt.status!="unknown")) return false;
   if(volume!="-1" && !BridgeDigits(volume)) return false;
   receipt.volume_micros=StringToInteger(volume);
   return true;
}

bool BridgeReadReceipt(const string commandId,BridgeReceipt &receipt)
{
   if(!BridgeUuid(commandId)) return false;
   int handle=FileOpen(BridgeJournalPath(commandId),FILE_READ|FILE_CSV|FILE_ANSI|FILE_COMMON,'|');
   if(handle==INVALID_HANDLE) return false;
   bool valid=BridgeReadReceiptHandle(handle,commandId,receipt);
   FileClose(handle);
   return valid;
}

bool BridgeSavePending(const string commandId)
{
   int handle=FileOpen(bridge_journal_directory+"pending.txt",FILE_WRITE|FILE_TXT|FILE_ANSI|FILE_COMMON);
   if(handle==INVALID_HANDLE) return false;
   uint written=FileWriteString(handle,commandId+"\r\n");
   FileFlush(handle);
   FileClose(handle);
   return written>0;
}

void BridgeUnknownReceipt(const string commandId,const string errorCode)
{
   bridge_receipt.command_id=commandId;
   bridge_receipt.status="unknown";
   bridge_receipt.ticket="";
   bridge_receipt.volume_micros=-1;
   bridge_receipt.error_code=errorCode;
   bridge_has_receipt=true;
   BridgeMarkDirty();
}

bool BridgeWriteReceipt(const int handle,const BridgeReceipt &receipt)
{
   if(!FileSeek(handle,0,SEEK_SET)) return false;
   uint written=FileWrite(handle,receipt.command_id,receipt.status,receipt.ticket,IntegerToString(receipt.volume_micros),receipt.error_code);
   FileFlush(handle);
   return written>0;
}

bool BridgeAllowedUrl(const string url,const bool allowLocalHttp)
{
   if(StringFind(url,"?")>=0 || StringFind(url,"#")>=0 || StringFind(url,"\\")>=0) return false;
   for(int index=0;index<StringLen(url);index++)
   {
      ushort character=StringGetCharacter(url,index);
      if(character<=32 || character==127) return false;
   }
   bool secure=StringFind(url,"https://")==0;
   if(!secure && (!allowLocalHttp || StringFind(url,"http://")!=0)) return false;
   string authority=StringSubstr(url,secure ? 8 : 7);
   int slash=StringFind(authority,"/");
   if(slash>=0) authority=StringSubstr(authority,0,slash);
   if(authority=="" || StringFind(authority,"@")>=0) return false;
   string host=authority;
   int colon=StringFind(authority,":");
   if(colon>=0)
   {
      host=StringSubstr(authority,0,colon);
      string port=StringSubstr(authority,colon+1);
      if(!BridgeDigits(port) || StringToInteger(port)<1 || StringToInteger(port)>65535) return false;
   }
   for(int index=0;index<StringLen(host);index++)
   {
      ushort character=StringGetCharacter(host,index);
      if(!((character>=48 && character<=57) || (character>=65 && character<=90) || (character>=97 && character<=122) || character==45 || character==46)) return false;
   }
   return host!="" && (secure || host=="localhost" || host=="127.0.0.1");
}

bool BridgeInitialize(string baseUrl,const string token,const bool allowLocalHttp,const string identityScope)
{
   while(StringLen(baseUrl)>0 && StringSubstr(baseUrl,StringLen(baseUrl)-1)=="/") baseUrl=StringSubstr(baseUrl,0,StringLen(baseUrl)-1);
   if(!BridgeAllowedUrl(baseUrl,allowLocalHttp) || StringLen(token)<32 || StringLen(token)>200 || StringFind(token,"\r")>=0 || StringFind(token,"\n")>=0)
   {
      Print("Duplikat: invalid server URL or agent token. HTTPS is required; HTTP is restricted to explicit loopback development.");
      return false;
   }
   bridge_base_url=baseUrl;
   bridge_token=token;
   uint scopeHash=2166136261;
   string scope=baseUrl+"|"+identityScope;
   for(int index=0;index<StringLen(scope);index++) scopeHash=(scopeHash^(uint)StringGetCharacter(scope,index))*16777619;
   bridge_journal_directory="Duplikat\\"+StringFormat("%08x",scopeHash)+"\\";
   MathSrand((int)(GetTickCount()^(uint)GetMicrosecondCount()));
   bridge_session=StringFormat("s%08x%08x%08x%08x",GetTickCount(),(uint)GetMicrosecondCount(),(uint)TimeLocal(),(uint)MathRand());
   bridge_sequence=1;
   bridge_pending_body="";
   bridge_local_relay=false;
   bridge_snapshot_dirty=true;
   bridge_pending_fingerprint="";
   bridge_last_fingerprint="";
   bridge_last_upload_micros=0;
   bridge_has_receipt=false;
   int handle=FileOpen(bridge_journal_directory+"pending.txt",FILE_READ|FILE_TXT|FILE_ANSI|FILE_COMMON);
   if(handle!=INVALID_HANDLE)
   {
      string pending=FileReadString(handle);
      FileClose(handle);
      if(BridgeUuid(pending))
      {
         if(!BridgeReadReceipt(pending,bridge_receipt)) BridgeUnknownReceipt(pending,"LOCAL_JOURNAL_UNREADABLE");
         bridge_has_receipt=true;
      }
   }
   return true;
}

bool BridgeParseCommand(const string line,BridgeCommand &command)
{
   string fields[];
   int count=StringSplit(line,'|',fields);
   bool netting=count==16 && fields[0]=="NETCOMMAND";
   if((!netting && (count!=12 || fields[0]!="COMMAND")) || !BridgeUuid(fields[1])) return false;
   if(fields[2]!="open" && fields[2]!="close" && fields[2]!="amend") return false;
   if(!BridgeSupportedSymbol(fields[3])) return false;
   if(fields[4]!="buy" && fields[4]!="sell") return false;
   if(!BridgeDigits(fields[5]) || !BridgeDigits(fields[6]) || !BridgeDecimal(fields[7]) || !BridgeDecimal(fields[8]) ||
      !BridgeDigits(fields[9]) || !BridgeDigits(fields[10]) || !BridgeDigits(fields[11])) return false;
   long volume=StringToInteger(fields[5]);
   long magic=StringToInteger(fields[9]);
   long issued=StringToInteger(fields[10]);
   long expires=StringToInteger(fields[11]);
   if(volume>100000000 || magic<1 || magic>2147483647 || (fields[2]!="amend" && volume<1)) return false;
   if(netting)
   {
      if(fields[2]=="amend" || !BridgeDigits(fields[12]) || !BridgeDigits(fields[13]) || !BridgeDigits(fields[14]) || StringLen(fields[15])!=64) return false;
      for(int index=0;index<64;index++)
      {
         ushort character=StringGetCharacter(fields[15],index);
         if(!((character>='0' && character<='9') || (character>='a' && character<='f'))) return false;
      }
      command.position_ref=fields[12]; command.before_volume_micros=StringToInteger(fields[13]);
      command.history_from_ms=StringToInteger(fields[14]); command.history_digest=fields[15];
      if(command.before_volume_micros<0 || command.before_volume_micros>1000000000000 || command.history_from_ms<1) return false;
      if(command.before_volume_micros==0 && (fields[6]!="0" || fields[12]!="0" || fields[2]!="open")) return false;
      if(command.before_volume_micros>0 && (StringToInteger(fields[6])<1 || StringToInteger(fields[12])<1)) return false;
      if(fields[2]=="close" && command.before_volume_micros<volume) return false;
   }
   else if(fields[2]=="open" && fields[6]!="0") return false;
   if(fields[2]!="open" && StringToInteger(fields[6])<1) return false;
   if(issued<1 || expires<=issued || expires-issued>(netting ? 30000 : 60000)) return false;
   command.id=fields[1]; command.kind=fields[2]; command.symbol=fields[3]; command.side=fields[4];
   command.volume_micros=volume; command.ticket=fields[6]; command.stop_loss=StringToDouble(fields[7]); command.take_profit=StringToDouble(fields[8]);
   command.magic=(int)magic; command.issued_at=issued; command.expires_at=expires;
   command.netting=netting;
   return true;
}

void BridgeRunCommand(const BridgeCommand &command)
{
   if(bridge_has_receipt)
   {
      Print("Duplikat: waiting for receipt acknowledgement; command not executed.");
      return;
   }
   if(FileIsExist(BridgeJournalPath(command.id),FILE_COMMON))
   {
      if(!BridgeReadReceipt(command.id,bridge_receipt)) BridgeUnknownReceipt(command.id,"LOCAL_JOURNAL_LOCKED");
      bridge_has_receipt=true;
      BridgeMarkDirty();
      BridgeSavePending(command.id);
      return;
   }
   // No FILE_SHARE_*: the command journal remains exclusively locked throughout the terminal operation.
   int handle=FileOpen(BridgeJournalPath(command.id),FILE_READ|FILE_WRITE|FILE_CSV|FILE_ANSI|FILE_COMMON,'|');
   if(handle==INVALID_HANDLE)
   {
      BridgeUnknownReceipt(command.id,"LOCAL_JOURNAL_UNAVAILABLE");
      BridgeSavePending(command.id);
      return;
   }
   // Recheck after taking the exclusive handle: another EA may have completed between FileIsExist and FileOpen.
   if(FileSize(handle)>0)
   {
      if(!BridgeReadReceiptHandle(handle,command.id,bridge_receipt)) BridgeUnknownReceipt(command.id,"LOCAL_JOURNAL_UNREADABLE");
      bridge_has_receipt=true;
      BridgeMarkDirty();
      FileClose(handle);
      BridgeSavePending(command.id);
      return;
   }
   BridgeUnknownReceipt(command.id,"EXECUTION_IN_PROGRESS");
   if(!BridgeWriteReceipt(handle,bridge_receipt) || !BridgeSavePending(command.id))
   {
      FileClose(handle);
      Print("Duplikat: durable journal could not be persisted; no trading request was sent.");
      return;
   }
   long now=BridgeNowMillis();
   if(!TerminalIdentityValid() || command.expires_at<=now || command.issued_at>now+5000)
   {
      bridge_receipt.status="rejected";
      bridge_receipt.error_code="IDENTITY_OR_COMMAND_EXPIRED";
   }
   else
   {
      TerminalExecute(command,bridge_receipt);
   }
   if(bridge_receipt.command_id!=command.id || (bridge_receipt.status!="filled" && bridge_receipt.status!="rejected" && bridge_receipt.status!="unknown"))
      BridgeUnknownReceipt(command.id,"INVALID_LOCAL_RESULT");
   if(!BridgeWriteReceipt(handle,bridge_receipt)) BridgeUnknownReceipt(command.id,"LOCAL_RESULT_NOT_PERSISTED");
   FileClose(handle);
   BridgeMarkDirty();
}

void BridgePoll()
{
   if(bridge_polling || !TerminalIdentityValid()) return;
   bridge_polling=true;
   long now=BridgeNowMillis();
   if(bridge_pending_body!="" && (now<bridge_pending_observed_at || now-bridge_pending_observed_at>25000))
   {
      bridge_sequence++;
      bridge_pending_body="";
   }
   if(bridge_pending_body=="")
   {
      ulong micros=GetMicrosecondCount();
      bool heartbeat=bridge_last_upload_micros==0 || micros-bridge_last_upload_micros>=1000000;
      if(!bridge_local_relay || bridge_detect_each_poll || bridge_snapshot_dirty || heartbeat)
      {
         string candidate=TerminalSnapshotBody(bridge_session,bridge_sequence,now);
         int boundary=StringFind(candidate,",\"account\":");
         string fingerprint=boundary>=0 ? StringSubstr(candidate,boundary) : candidate;
         if(candidate!="" && (!bridge_local_relay || bridge_snapshot_dirty || heartbeat || fingerprint!=bridge_last_fingerprint))
         {
            bridge_pending_observed_at=now;
            bridge_pending_body=candidate;
            bridge_pending_fingerprint=fingerprint;
            bridge_last_upload_micros=micros;
            bridge_snapshot_dirty=false;
         }
      }
   }
   bool pollOnly=bridge_local_relay && bridge_pending_body=="";
   if(bridge_pending_body=="" && !pollOnly)
   {
      bridge_polling=false;
      return;
   }
   string requestBody=pollOnly ? "{\"session_id\":"+BridgeJsonString(bridge_session)+",\"sequence\":"+IntegerToString(bridge_sequence)+"}" : bridge_pending_body;
   char body[];
   int length=StringToCharArray(requestBody,body,0,WHOLE_ARRAY,CP_UTF8);
   if(length>0) ArrayResize(body,length-1);
   char response[];
   string responseHeaders;
   string headers="Authorization: Bearer "+bridge_token+"\r\nContent-Type: application/json\r\nAccept: text/plain\r\n";
   if(bridge_local_relay)
   {
      headers+="X-Duplikat-Receipt-Pending: "+(bridge_has_receipt ? "1" : "0")+"\r\n";
      if(pollOnly) headers+="X-Duplikat-Poll: 1\r\n";
   }
   ResetLastError();
   string endpoint=bridge_local_relay ? bridge_relay_url+"/exchange" : bridge_base_url+"/api/terminal/v1/exchange";
   int status=WebRequest("POST",endpoint,headers,bridge_local_relay ? 150 : 5000,body,response,responseHeaders);
   if(status!=200)
   {
      if(status!=bridge_last_http_status) Print("Duplikat: exchange unavailable (HTTP ",status,"). Check terminal WebRequest allowlist and connection status. No order has been retried.");
      bridge_last_http_status=status;
      bridge_polling=false;
      return;
   }
   bridge_last_http_status=200;
   string text=CharArrayToString(response,0,ArraySize(response),CP_UTF8);
   StringReplace(text,"\r","");
   if(bridge_local_relay)
   {
      if(text=="WAIT") { bridge_polling=false; return; }
      if(StringFind(text,"PUSH\n")==0)
      {
         BridgeCommand pushed;
         if(!bridge_has_receipt && BridgeParseCommand(StringSubstr(text,5),pushed)) BridgeRunCommand(pushed);
         bridge_polling=false;
         return;
      }
      if(StringFind(text,"REPLY\n")!=0 || pollOnly) { bridge_polling=false; return; }
      text=StringSubstr(text,6);
   }
   string lines[];
   string acknowledgement[];
   if(StringLen(text)>8192 || StringSplit(text,'\n',lines)<2 || StringSplit(lines[0],'|',acknowledgement)!=3 || acknowledgement[0]!="OK" ||
      !BridgeDigits(acknowledgement[1]) || StringToInteger(acknowledgement[1])!=bridge_sequence)
   {
      Print("Duplikat: invalid exchange response; no command executed.");
      bridge_polling=false;
      return;
   }
   if(ArraySize(lines)<3 || !BridgeEventsAcknowledge(lines[2]))
   {
      Print("Duplikat: event journal acknowledgement invalid; no command executed.");
      bridge_polling=false;
      return;
   }
   if(bridge_has_receipt && acknowledgement[2]==bridge_receipt.command_id)
   {
      bridge_has_receipt=false;
      FileDelete(bridge_journal_directory+"pending.txt",FILE_COMMON);
   }
   bridge_sequence++;
   bridge_pending_body="";
   bridge_last_fingerprint=bridge_pending_fingerprint;
   bridge_pending_fingerprint="";
   if(lines[1]!="NONE")
   {
      BridgeCommand command;
      if(BridgeParseCommand(lines[1],command)) BridgeRunCommand(command);
      else Print("Duplikat: command validation failed; no order executed.");
   }
   bridge_polling=false;
}

void BridgeShutdown()
{
   BridgeEventsClose();
   bridge_token="";
   bridge_pending_body="";
}

#endif
