#ifndef DUPLIKAT_FINANCIAL_MQH
#define DUPLIKAT_FINANCIAL_MQH

// Dedicated read-only EA: no order functions, trade polling or receipt journal.
string financial_origin="";
string financial_token="";
string financial_pending="";
string financial_plan="";
string financial_page="";
long financial_from=0;
long financial_to=0;
int financial_index=0;
long financial_next_attempt=0;
bool financial_busy=false;

string FinancialJson(const string value)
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

bool FinancialUnsigned(const string value)
{
   if(StringLen(value)<1 || StringLen(value)>16) return false;
   for(int index=0;index<StringLen(value);index++)
      if(StringGetCharacter(value,index)<48 || StringGetCharacter(value,index)>57) return false;
   return StringToInteger(value)>=0 && IntegerToString(StringToInteger(value))==value;
}

bool FinancialReference(const string value,const int maximum=100)
{
   if(StringLen(value)<1 || StringLen(value)>maximum) return false;
   for(int index=0;index<StringLen(value);index++)
   {
      ushort c=StringGetCharacter(value,index);
      if(!((c>=48 && c<=57) || (c>=65 && c<=90) || (c>=97 && c<=122) || c==95 || c==46 || c==35 || c==45 || (maximum==100 && c==58))) return false;
   }
   return true;
}

bool FinancialUuid(const string value)
{
   if(StringLen(value)!=36) return false;
   for(int index=0;index<36;index++)
   {
      ushort c=StringGetCharacter(value,index);
      if(index==8 || index==13 || index==18 || index==23) { if(c!=45) return false; }
      else if(!((c>=48 && c<=57) || (c>=97 && c<=102))) return false;
   }
   return true;
}

bool FinancialMoney(const double value,string &result,const int digits=8)
{
   if(!MathIsValidNumber(value) || MathAbs(value)>=1000000000000000000.0 || digits<0 || digits>10) return false;
   result=DoubleToString(value,digits);
   if(!MathIsValidNumber(StringToDouble(result)) || StringToDouble(result)!=value) return false;
   if(StringToDouble(result)==0) result="0";
   return true;
}

bool FinancialInitialize(string origin,const string token,const bool allowLocal)
{
   while(StringLen(origin)>0 && StringSubstr(origin,StringLen(origin)-1)=="/") origin=StringSubstr(origin,0,StringLen(origin)-1);
   bool secure=StringFind(origin,"https://")==0;
   bool local=StringFind(origin,"http://127.0.0.1")==0 || StringFind(origin,"http://localhost")==0;
   if(!secure && !(allowLocal && local)) return false;
   string authority=StringSubstr(origin,secure ? 8 : 7);
   if(authority=="" || StringFind(authority,"/")>=0 || StringFind(authority,"@")>=0 || StringFind(authority,"?")>=0 || StringFind(authority,"#")>=0 || StringFind(authority,"\\")>=0) return false;
   string host=authority;
   int colon=StringFind(authority,":");
   if(colon>=0)
   {
      host=StringSubstr(authority,0,colon);
      string port=StringSubstr(authority,colon+1);
      if(!FinancialUnsigned(port) || StringToInteger(port)<1 || StringToInteger(port)>65535) return false;
   }
   if(host=="" || (!secure && host!="localhost" && host!="127.0.0.1")) return false;
   for(int index=0;index<StringLen(host);index++)
   {
      ushort c=StringGetCharacter(host,index);
      if(!((c>=48 && c<=57) || (c>=65 && c<=90) || (c>=97 && c<=122) || c==45 || c==46)) return false;
   }
   if(StringLen(token)!=67 || StringSubstr(token,0,3)!="dt_") return false;
   for(int index=3;index<67;index++)
   {
      ushort c=StringGetCharacter(token,index);
      if(!((c>=48 && c<=57) || (c>=97 && c<=102))) return false;
   }
   financial_origin=origin;
   financial_token=token;
   return true;
}

int FinancialPost(const string path,const string body,string &reply)
{
   char payload[],response[];
   StringToCharArray(body,payload,0,WHOLE_ARRAY,CP_UTF8);
   if(ArraySize(payload)>0) ArrayResize(payload,ArraySize(payload)-1);
   string responseHeaders="";
   int status=WebRequest("POST",financial_origin+"/api/terminal/v1/financial/"+path,
      "Content-Type: application/json\r\nAuthorization: Bearer "+financial_token+"\r\n",5000,payload,response,responseHeaders);
   reply=CharArrayToString(response,0,-1,CP_UTF8);
   StringTrimLeft(reply); StringTrimRight(reply);
   return status;
}

void FinancialReset(const int delaySeconds)
{
   financial_pending="";
   financial_plan="";
   financial_page="";
   financial_next_attempt=(long)TimeGMT()+delaySeconds;
}

void FinancialPoll()
{
   if(financial_busy || !FinancialIdentityValid() || (long)TimeGMT()<financial_next_attempt) return;
   financial_busy=true;
   if(financial_pending=="")
   {
      string reply="";
      int status=FinancialPost("plan","{\"observed_at\":"+IntegerToString((long)TimeGMT()*1000)+",\"account\":"+FinancialAccountJson()+"}",reply);
      if(status!=200 || StringFind(reply,"WAIT|")==0)
      {
         FinancialReset(status==401 || status==403 ? 300 : 60);
         financial_busy=false;
         return;
      }
      string fields[];
      if(StringSplit(reply,'|',fields)!=7 || fields[0]!="HISTORY" || !FinancialUuid(fields[1]) || !FinancialUuid(fields[2]) ||
         !FinancialUnsigned(fields[3]) || !FinancialUnsigned(fields[4]) || !FinancialUnsigned(fields[5]) || fields[6]!="200")
      {
         FinancialReset(60); financial_busy=false; return;
      }
      financial_plan=fields[1]; financial_page=fields[2];
      financial_from=StringToInteger(fields[3]); financial_to=StringToInteger(fields[4]);
      long index=StringToInteger(fields[5]);
      if(financial_from<1 || financial_to<financial_from || index>100000000)
      {
         FinancialReset(60); financial_busy=false; return;
      }
      financial_index=(int)index;
      int total=0,next=financial_index;
      bool complete=false;
      string reason="history_unavailable",deals="",historyDigest="";
      FinancialCollect(financial_from,financial_to,financial_index,total,next,complete,reason,deals,historyDigest);
      if(!FinancialIdentityValid()) { FinancialReset(60); financial_busy=false; return; }
      financial_pending="{\"observed_at\":"+IntegerToString((long)TimeGMT()*1000)+",\"account\":"+FinancialAccountJson()+
         ",\"plan_id\":"+FinancialJson(financial_plan)+",\"page_id\":"+FinancialJson(financial_page)+
         ",\"index\":"+IntegerToString(financial_index)+",\"next_index\":"+IntegerToString(next)+",\"total\":"+IntegerToString(total)+
         ",\"complete\":"+(complete ? "true" : "false")+",\"history_digest\":"+(historyDigest=="" ? "null" : FinancialJson(historyDigest))+
         ",\"reason\":"+FinancialJson(reason)+",\"deals\":["+deals+"]}";
   }
   string reply="";
   int status=FinancialPost("page",financial_pending,reply);
   if(status==200 && reply=="ACK|"+financial_page) FinancialReset(5);
   else if(status==401 || status==403 || status==409 || status==422) FinancialReset(status==409 ? 5 : 300);
   else financial_next_attempt=(long)TimeGMT()+30;
   financial_busy=false;
}

#endif
